<?php

use App\Actions\Insights\SyncChannelInsights;
use App\Actions\Insights\SyncChannelPosts;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use App\Insights\InsightsHistory;
use App\Insights\MetricsSources;
use App\Jobs\Insights\SyncChannelPostsJob;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Tools\AnalyzePostHistory;
use App\Mcp\Tools\ListPostHistory;
use App\Models\ChannelPost;
use App\Models\InsightsSyncState;
use App\Support\SafeHttp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Insights\SeedsInsights;
use Tests\Feature\Mcp\Support\UsesMcp;

uses(SeedsInsights::class, UsesMcp::class);

/*
| The full post history: every post of a Threads profile
| back to the first one, made through Zenister or not, the numbers of
| young posts hourly and of old ones weekly, and the MCP tools that list
| and analyse it.
*/

beforeEach(function () {
    // A Monday, 10:00 in Kuala Lumpur.
    $this->travelTo(CarbonImmutable::parse('2026-11-30 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    $this->fakeDns();
    [$this->user, $this->team] = $this->workspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->insightsPlan($this->team, historyDays: null);
    $this->channel = $this->insightsChannel($this->team, 'threads', ['external_id' => '555', 'name' => 'Kopi on Threads']);
});

afterEach(fn () => SafeHttp::resolveUsing(null));

/**
 * A Threads profile with `$pages` of posts (each a list of [id, timestamp, extra])
 * and numbers per post id. Every page but the last has a cursor.
 */
function fakeThreadsProfile(array $pages, array $numbers = [], ?int $rateLimitOnPage = null): void
{
    Http::fake(function (Request $request) use ($pages, $numbers, $rateLimitOnPage) {
        $url = urldecode($request->url());

        if (preg_match('#/555/threads\?#', $url) === 1) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $index = isset($query['after']) ? (int) substr((string) $query['after'], 1) : 0;

            if ($rateLimitOnPage !== null && $index === $rateLimitOnPage) {
                return Http::response(['error' => ['message' => 'Too many calls', 'code' => 4]], 400);
            }

            $items = array_map(fn (array $post) => [
                'id' => $post[0], 'timestamp' => $post[1], 'text' => $post[2]['text'] ?? "Post {$post[0]}",
                'permalink' => "https://www.threads.com/@kopi/post/{$post[0]}", 'media_type' => $post[2]['type'] ?? 'TEXT_POST',
                'is_quote_post' => $post[2]['quote'] ?? false,
            ], $pages[$index] ?? []);

            return Http::response([
                'data' => $items,
                'paging' => ['cursors' => ['before' => 'b', 'after' => 'c'.($index + 1)]],
            ]);
        }

        if (preg_match('#/([\w-]+)/insights\?#', $url, $match) === 1) {
            $values = $numbers[$match[1]] ?? ['views' => 10, 'likes' => 1];

            return Http::response(['data' => array_map(
                fn (string $name, int $value) => ['name' => $name, 'period' => 'lifetime', 'values' => [['value' => $value]]],
                array_keys($values),
                $values,
            )]);
        }

        return Http::response(['error' => ['message' => "Unexpected {$url}"]], 500);
    });
}

function syncPosts($channel): bool
{
    return app(SyncChannelPosts::class)->handle($channel->fresh());
}

function threadsPosts(string $method): array
{
    return Http::recorded(fn (Request $request) => str_contains(urldecode($request->url()), $method))->all();
}

it('lists a Threads profile page by page and stops after the first post', function () {
    fakeThreadsProfile([
        [['t-3', '2026-11-29T01:00:00+0000', ['quote' => true]], ['t-2', '2026-11-20T01:00:00+0000', ['type' => 'REPOST_FACADE']]],
        [['t-1', '2024-01-02T01:00:00+0000', ['type' => 'IMAGE', 'text' => '']]],
    ]);

    $source = app(MetricsSources::class)->source('threads');
    $first = $source->listPosts($this->contextOf($this->channel));
    $second = $source->listPosts($this->contextOf($this->channel), $first->next);
    $last = $source->listPosts($this->contextOf($this->channel), $second->next);

    expect($first->next)->toBe('c1')
        ->and(array_map(fn ($post) => [$post->externalId, $post->kind], $first->posts))->toBe([['t-3', 'quote'], ['t-2', 'repost']])
        ->and($second->posts[0]->mediaType)->toBe('image')
        ->and($second->posts[0]->text)->toBeNull()
        ->and($second->posts[0]->publishedAt->toIso8601String())->toBe('2024-01-02T01:00:00+00:00')
        ->and($last->posts)->toBe([])
        ->and($last->next)->toBeNull();

    $sent = threadsPosts('/555/threads?')[0][0];
    expect(urldecode($sent->url()))->toContain('limit=100')->toContain('fields=id,text,timestamp,permalink,media_type');
});

it('imports the whole history, links the posts made with Zenister and reads every post\'s numbers', function () {
    $target = $this->publishedTarget($this->channel, 't-3', '2026-11-29 01:00:00', 'Made in Zenister');

    fakeThreadsProfile(
        [
            [['t-3', '2026-11-29T01:00:00+0000'], ['t-2', '2026-11-20T01:00:00+0000', ['type' => 'REPOST_FACADE']]],
            [['t-1', '2024-01-02T01:00:00+0000']],
        ],
        ['t-3' => ['views' => 500, 'likes' => 40, 'replies' => 5, 'reposts' => 2], 't-1' => ['views' => 90, 'likes' => 3]],
    );

    expect(syncPosts($this->channel))->toBeFalse();

    $state = InsightsSyncState::query()->find($this->channel->id);
    $posts = ChannelPost::query()->orderBy('published_at')->get()->keyBy('external_id');

    expect($state->history_completed_at)->not->toBeNull()
        ->and($state->history_cursor)->toBeNull()
        ->and($posts->keys()->all())->toBe(['t-1', 't-2', 't-3'])
        ->and($posts['t-3']->post_target_id)->toBe($target->id)
        ->and($posts['t-3']->impressions)->toBe(500)
        ->and($posts['t-3']->engagement)->toBe(47)
        ->and($posts['t-3']->likes)->toBe(40)
        ->and($posts['t-3']->comments)->toBe(5)
        ->and($posts['t-3']->shares)->toBe(2)
        ->and($posts['t-1']->impressions)->toBe(90)
        // A repost is listed but has no numbers of its own: never asked for.
        ->and($posts['t-2']->kind)->toBe('repost')
        ->and($posts['t-2']->metrics_synced_at)->toBeNull()
        ->and(threadsPosts('/t-2/insights'))->toBe([]);
});

it('stops at a rate limit and carries on from the same page later', function () {
    fakeThreadsProfile([
        [['t-3', '2026-11-29T01:00:00+0000']],
        [['t-2', '2025-06-01T01:00:00+0000']],
        [['t-1', '2024-01-02T01:00:00+0000']],
    ], rateLimitOnPage: 1);

    expect(syncPosts($this->channel))->toBeTrue();

    $state = InsightsSyncState::query()->find($this->channel->id);

    expect($state->history_cursor)->toBe('c1')
        ->and($state->history_completed_at)->toBeNull()
        ->and($state->retry_at)->not->toBeNull()
        ->and($state->history_error)->toContain('limiting requests')
        ->and(ChannelPost::query()->count())->toBe(1);

    // Too early: nothing is called.
    $calls = count(Http::recorded());
    expect(syncPosts($this->channel))->toBeTrue()->and(count(Http::recorded()))->toBe($calls);

    $this->resetHttp();
    fakeThreadsProfile([
        [['t-3', '2026-11-29T01:00:00+0000']],
        [['t-2', '2025-06-01T01:00:00+0000']],
        [['t-1', '2024-01-02T01:00:00+0000']],
    ]);
    $this->travel(2)->hours();

    expect(syncPosts($this->channel))->toBeFalse()
        ->and(ChannelPost::query()->pluck('external_id')->sort()->values()->all())->toBe(['t-1', 't-2', 't-3'])
        // It picked up at page 1, not from the start.
        ->and(urldecode(threadsPosts('/555/threads?')[0][0]->url()))->toContain('after=c1')
        ->and(InsightsSyncState::query()->find($this->channel->id)->history_error)->toBeNull();
});

it('looks for new posts hourly, reads young posts hourly and old ones weekly', function () {
    $pages = [[['t-2', '2026-11-29T01:00:00+0000']], [['t-1', '2025-01-02T01:00:00+0000']]];
    fakeThreadsProfile($pages);
    syncPosts($this->channel);

    $state = InsightsSyncState::query()->find($this->channel->id);
    expect(app(SyncChannelPosts::class)->hasWork($this->channel, $state, now()->toImmutable()))->toBeFalse();

    // An hour later: a new post, and the young post is due again; the old one is not.
    $this->travel(61)->minutes();
    $this->resetHttp();
    fakeThreadsProfile([[['t-3', '2026-11-30T02:30:00+0000'], ['t-2', '2026-11-29T01:00:00+0000']], [['t-1', '2025-01-02T01:00:00+0000']]]);

    syncPosts($this->channel);

    expect(ChannelPost::query()->where('external_id', 't-3')->exists())->toBeTrue()
        ->and(threadsPosts('/t-3/insights'))->toHaveCount(1)
        ->and(threadsPosts('/t-2/insights'))->toHaveCount(1)
        ->and(threadsPosts('/t-1/insights'))->toBe([])
        // It stopped at the first page, which held a post it knew.
        ->and(threadsPosts('/555/threads?'))->toHaveCount(1);

    // A week later the old post is read again too.
    $this->travel(7)->days();
    $this->resetHttp();
    fakeThreadsProfile([[['t-3', '2026-11-30T02:30:00+0000']]]);

    syncPosts($this->channel);

    expect(threadsPosts('/t-1/insights'))->toHaveCount(1);
});

it('copies the numbers the daily sync reads onto the post history', function () {
    $target = $this->publishedTarget($this->channel, 't-9', '2026-11-29 01:00:00');

    DB::table('channel_posts')->insert([
        'id' => (string) str()->uuid7(), 'team_id' => $this->team->id, 'channel_id' => $this->channel->id, 'platform' => 'threads',
        'external_id' => 't-9', 'kind' => 'post', 'published_at' => '2026-11-29 01:00:00', 'created_at' => now(), 'updated_at' => now(),
    ]);

    Http::fake([
        'graph.threads.net/*/555/threads_insights*' => Http::response(['data' => []]),
        'graph.threads.net/*/t-9/insights*' => Http::response(['data' => [
            ['name' => 'views', 'values' => [['value' => 300]]],
            ['name' => 'likes', 'values' => [['value' => 12]]],
        ]]),
    ]);

    app(SyncChannelInsights::class)->handle($this->channel->fresh());

    $post = ChannelPost::query()->where('external_id', 't-9')->first();

    expect($post->impressions)->toBe(300)
        ->and($post->likes)->toBe(12)
        ->and($post->post_target_id)->toBe($target->id)
        ->and($post->metrics_synced_at)->not->toBeNull();
});

it('queues only the channels with work left', function () {
    Queue::fake();
    $other = $this->insightsChannel($this->team, 'bluesky', ['external_id' => 'did:plc:1']);

    $this->artisan('insights:posts')->assertSuccessful();

    Queue::assertPushed(SyncChannelPostsJob::class, 1);
    Queue::assertPushed(SyncChannelPostsJob::class, fn ($job) => $job->channelId === $this->channel->id);

    // Done and freshly checked: nothing to do.
    InsightsSyncState::query()->create(['channel_id' => $this->channel->id, 'team_id' => $this->team->id, 'platform' => 'threads'])
        ->forceFill(['history_completed_at' => now(), 'history_checked_at' => now()])->save();
    Queue::fake();

    $this->artisan('insights:posts')->assertSuccessful();
    Queue::assertNothingPushed();

    expect($other)->not->toBeNull();
});

/*
| MCP
*/

function storedPost(object $test, string $id, string $at, array $values = []): void
{
    DB::table('channel_posts')->insert([
        'id' => (string) str()->uuid7(), 'team_id' => $test->team->id, 'channel_id' => $test->channel->id, 'platform' => 'threads',
        'external_id' => $id, 'kind' => 'post', 'text' => "Post {$id}", 'published_at' => $at, 'metrics_synced_at' => now(),
        'created_at' => now(), 'updated_at' => now(), ...$values,
    ]);
}

function mcpEverything(object $test, ?int $historyDays = null): void
{
    $test->planFor($test->team->refresh(), [
        Feature::Mcp->value => true,
        Feature::Insights->value => true,
        Limit::ApiCallsMonthly->value => null,
        Limit::InsightsHistoryDays->value => $historyDays,
        TeamEntitlements::CONNECTORS => '*',
    ]);
    app(Entitlements::class)->flush();
    app(InsightsHistory::class)->flush();
}

it('lists and analyses the history through MCP', function () {
    mcpEverything($this);
    storedPost($this, 'a', '2024-03-04 01:00:00', ['impressions' => 1000, 'engagement' => 100, 'likes' => 80, 'media_type' => 'image']);
    storedPost($this, 'b', '2025-07-07 13:00:00', ['impressions' => 200, 'engagement' => 40, 'likes' => 30, 'media_type' => 'text_post']);
    storedPost($this, 'c', '2026-11-29 01:00:00', ['impressions' => 600, 'engagement' => 12, 'likes' => 10, 'media_type' => 'text_post']);
    storedPost($this, 'r', '2026-11-28 01:00:00', ['kind' => 'repost']);
    InsightsSyncState::query()->create(['channel_id' => $this->channel->id, 'team_id' => $this->team->id, 'platform' => 'threads'])
        ->forceFill(['history_started_at' => now(), 'history_completed_at' => now()])->save();

    $this->actingThroughMcp($this->user, $this->team);

    $this->tool(ListPostHistory::class, ['sort' => 'engagement_rate', 'limit' => 2])
        ->assertOk()
        ->assertStructuredContentPath('total', 3)
        ->assertStructuredContentPath('next_offset', 2)
        ->assertStructuredContentPath('data.0.external_id', 'b')
        ->assertStructuredContentPath('data.0.metrics.engagement_rate', 20)
        ->assertStructuredContentPath('history.0.history', 'complete')
        ->assertStructuredContentPath('history.0.posts', 4);

    $this->tool(AnalyzePostHistory::class, ['channel' => $this->channel->id, 'top' => 2])
        ->assertOk()
        ->assertStructuredContentPath('posts', 3)
        ->assertStructuredContentPath('first_post_at', '2024-03-04T09:00:00+08:00')
        ->assertStructuredContentPath('overall.impressions', 1800)
        ->assertStructuredContentPath('overall.engagement_rate', 8.44)
        ->assertStructuredContentPath('overall.median_impressions', 600)
        ->assertStructuredContentPath('by_month.0.key', '2024-03')
        ->assertStructuredContentPath('by_media_type.0.key', 'text_post')
        ->assertStructuredContentPath('by_media_type.0.posts', 2)
        ->assertStructuredContentPath('top_by_engagement.0.external_id', 'a')
        // Only posts seen at least as often as the median (600) are ranked by rate.
        ->assertStructuredContentPath('top_by_engagement_rate.0.external_id', 'a')
        ->assertStructuredContentPath('top_by_engagement_rate_min_impressions', 600);

    $this->tool(AnalyzePostHistory::class, ['kind' => 'all'])->assertOk()->assertStructuredContentPath('posts', 4);
});

it('keeps the history behind the plan\'s history, the feature and the scope', function () {
    mcpEverything($this, historyDays: 365);
    storedPost($this, 'old', '2024-03-04 01:00:00', ['impressions' => 10]);
    storedPost($this, 'new', '2026-11-01 01:00:00', ['impressions' => 20]);

    $this->actingThroughMcp($this->user, $this->team);

    // Without `from`, only the plan's history is read.
    $this->tool(ListPostHistory::class)->assertOk()->assertStructuredContentPath('total', 1)->assertStructuredContentPath('plan_history_starts', '2025-12-01');
    $this->tool(AnalyzePostHistory::class, ['from' => '2024-01-01'])->assertHasErrors()->assertStructuredContentPath('code', 'plan_limit_reached');

    $this->actingThroughMcp($this->user, $this->team, [Scopes::POSTS_READ]);
    $this->tool(ListPostHistory::class)->assertHasErrors()->assertStructuredContentPath('code', 'insufficient_scope');

    $this->planFor($this->team->refresh(), [Feature::Mcp->value => true, Feature::Insights->value => false, Limit::ApiCallsMonthly->value => null]);
    app(Entitlements::class)->flush();
    $this->actingThroughMcp($this->user, $this->team);
    $this->tool(AnalyzePostHistory::class)->assertHasErrors()->assertStructuredContentPath('code', 'feature_not_in_plan');
});
