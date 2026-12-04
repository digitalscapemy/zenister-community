<?php

use App\Actions\Insights\RequestInsightsSync;
use App\Actions\Insights\SyncChannelInsights;
use App\Enums\ChannelStatus;
use App\Exceptions\FeatureNotInPlan;
use App\Insights\MetricsSources;
use App\Jobs\Insights\SyncChannelInsightsJob;
use App\Models\InsightsSyncState;
use App\Support\SafeHttp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Insights\SeedsInsights;

uses(SeedsInsights::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->fakeDns();
    [$this->user, $this->team] = $this->workspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->insightsPlan($this->team);
});

afterEach(fn () => SafeHttp::resolveUsing(null));

function syncInsights($channel): InsightsSyncState
{
    return app(SyncChannelInsights::class)->handle($channel->fresh());
}

/** A Facebook Page that answers every insights call. `$days` = [end_time => [views, viewers, engagements]]. */
function fakeFacebookInsights(array $days = [], array $posts = [], int $followers = 2500): void
{
    Http::fake(function (Request $request) use ($days, $posts, $followers) {
        $url = urldecode($request->url());

        if (str_contains($url, '/insights?')) {
            $series = fn (string $name, int $index) => ['name' => $name, 'period' => 'day', 'values' => array_map(
                fn (string $end) => ['value' => $days[$end][$index], 'end_time' => $end],
                array_keys($days),
            )];

            return Http::response(['data' => [$series('page_media_view', 0), $series('page_total_media_view_unique', 1), $series('page_post_engagements', 2)]]);
        }

        // A post is read on its own: /{page}_{post}?fields=…
        if (preg_match('~/(\d+_[^/?]+)\?~', $url, $m) === 1) {
            return isset($posts[$m[1]])
                ? Http::response(['id' => $m[1], ...$posts[$m[1]]])
                : Http::response(['error' => ['message' => 'Unsupported get request', 'code' => 100, 'error_subcode' => 33]], 400);
        }

        return Http::response(['followers_count' => $followers]);
    });
}

function facebookPost(int $views, int $clicks, int $likes): array
{
    return [
        'reactions' => ['summary' => ['total_count' => $likes]], 'comments' => ['summary' => ['total_count' => 0]],
        'insights' => ['data' => [
            ['name' => 'post_media_view', 'values' => [['value' => $views]]],
            ['name' => 'post_clicks', 'values' => [['value' => $clicks]]],
        ]],
    ];
}

it('stores channel days, today\'s followers and post totals, on workspace days', function () {
    // 01:30 on 25 November in Kuala Lumpur, still 24 November in UTC.
    $this->travelTo(CarbonImmutable::parse('2026-11-24 17:30:00', 'UTC'));

    $channel = $this->insightsChannel($this->team, 'facebook', ['external_id' => '1001', 'kind' => 'page']);
    $target = $this->publishedTarget($channel, '1001_1', '2026-11-24 16:30:00');

    fakeFacebookInsights(
        ['2026-11-24T08:00:00+0000' => [120, 90, 14], '2026-11-21T08:00:00+0000' => [60, 40, 5]],
        ['1001_1' => facebookPost(900, 31, 20)],
    );

    $state = syncInsights($channel);

    expect($state->status)->toBe(InsightsSyncState::OK)
        ->and($state->synced_through)->toBe('2026-11-25')
        ->and($state->last_synced_at->toIso8601String())->toBe('2026-11-24T17:30:00+00:00');

    $day = $this->storedDay($channel, '2026-11-23');
    $old = $this->storedDay($channel, '2026-11-20');
    $today = $this->storedDay($channel, '2026-11-25');

    expect((int) $day->impressions)->toBe(120)
        ->and((int) $day->reach)->toBe(90)
        ->and((int) $day->engagement)->toBe(14)
        ->and($day->followers)->toBeNull()
        // Inside the days Facebook may still correct.
        ->and((bool) $day->is_final)->toBeFalse()
        ->and((bool) $old->is_final)->toBeTrue()
        // Followers are today's level, on the workspace's "today".
        ->and((int) $today->followers)->toBe(2500)
        ->and($today->impressions)->toBeNull()
        // Clicks only exist per post: the post went out today, so all of them count for today.
        ->and((int) $today->clicks)->toBe(31)
        ->and($today->reach)->toBeNull();

    $snapshot = DB::table('post_metrics_daily')->where('post_target_id', $target->id)->sole();
    $latest = json_decode(DB::table('post_targets')->where('id', $target->id)->value('metrics_latest'), true);

    expect(substr((string) $snapshot->day, 0, 10))->toBe('2026-11-25')
        ->and((int) $snapshot->impressions)->toBe(900)
        ->and($snapshot->reach)->toBeNull()
        ->and($latest)->toMatchArray(['impressions' => 900, 'reach' => null, 'engagement' => 20, 'clicks' => 31])
        ->and($latest['breakdown'])->toBe(['likes' => 20, 'comments' => 0]);
});

it('reads the platform\'s history once, then only the days it may still correct', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-24 04:00:00', 'UTC'));

    $channel = $this->insightsChannel($this->team, 'facebook', ['external_id' => '1001', 'kind' => 'page']);
    fakeFacebookInsights(['2026-11-24T08:00:00+0000' => [1, 1, 1]]);

    $since = fn () => collect(Http::recorded(fn (Request $request) => str_contains($request->url(), '/insights')))
        ->map(fn (array $pair) => $pair[0]->data()['since'])->values()->all();

    syncInsights($channel);

    // 90 days back, in two calls of at most 90 days each.
    expect($since())->toBe(['2026-08-26', '2026-11-24']);

    $this->travelTo(CarbonImmutable::parse('2026-11-25 04:00:00', 'UTC'));
    $this->resetHttp();
    fakeFacebookInsights(['2026-11-24T08:00:00+0000' => [7, 7, 7]]);
    syncInsights($channel);

    // The day after: only from three days before the last synced day.
    expect($since())->toBe(['2026-11-21'])
        // Same channel, same day: the row is rewritten, not added.
        ->and(DB::table('channel_metrics_daily')->where('channel_id', $channel->id)->where('day', '2026-11-23')->count())->toBe(1)
        ->and((int) $this->storedDay($channel, '2026-11-23')->impressions)->toBe(7)
        // Yesterday's follower count is kept.
        ->and((int) $this->storedDay($channel, '2026-11-24')->followers)->toBe(2500)
        ->and((int) $this->storedDay($channel, '2026-11-25')->followers)->toBe(2500);
});

it('is idempotent within a day', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-24 04:00:00', 'UTC'));

    $channel = $this->insightsChannel($this->team, 'facebook', ['external_id' => '1001', 'kind' => 'page']);
    $this->publishedTarget($channel, '1001_1', '2026-11-24 02:00:00');
    fakeFacebookInsights(['2026-11-24T08:00:00+0000' => [120, 90, 14]], ['1001_1' => facebookPost(900, 31, 20)]);

    syncInsights($channel);
    $first = [DB::table('channel_metrics_daily')->orderBy('day')->get()->map(fn ($row) => (array) $row)->all(), DB::table('post_metrics_daily')->get()->map(fn ($row) => (array) $row)->all()];

    syncInsights($channel);
    $second = [DB::table('channel_metrics_daily')->orderBy('day')->get()->map(fn ($row) => (array) $row)->all(), DB::table('post_metrics_daily')->get()->map(fn ($row) => (array) $row)->all()];

    expect($second)->toEqual($first)
        ->and(InsightsSyncState::query()->count())->toBe(1);
});

it('adds up what posts gained in a day where the platform has no daily numbers', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-24 04:00:00', 'UTC'));

    $channel = $this->insightsChannel($this->team, 'bluesky', ['external_id' => 'did:plc:ada', 'metadata' => ['service' => 'https://bsky.social']]);
    $this->publishedTarget($channel, 'at://did:plc:ada/app.bsky.feed.post/new', '2026-11-24 02:00:00');
    $this->publishedTarget($channel, 'at://did:plc:ada/app.bsky.feed.post/old', '2026-11-20 02:00:00');

    $bluesky = fn (int $new, int $old) => Http::fake([
        '*/xrpc/app.bsky.actor.getProfile*' => Http::response(['followersCount' => 64]),
        '*/xrpc/app.bsky.feed.getPosts*' => Http::response(['posts' => [
            ['uri' => 'at://did:plc:ada/app.bsky.feed.post/new', 'likeCount' => $new, 'repostCount' => 0, 'replyCount' => 0],
            ['uri' => 'at://did:plc:ada/app.bsky.feed.post/old', 'likeCount' => $old, 'repostCount' => 0, 'replyCount' => 0],
        ]]),
    ]);

    $bluesky(5, 100);
    syncInsights($channel);

    $first = $this->storedDay($channel, '2026-11-24');

    // The new post counts in full; the old one has no "before" yet, so its 100 are not today's.
    expect((int) $first->engagement)->toBe(5)
        ->and((int) $first->followers)->toBe(64)
        // Bluesky has no impressions, reach or clicks: null, not zero.
        ->and($first->impressions)->toBeNull()
        ->and($first->reach)->toBeNull()
        ->and($first->clicks)->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2026-11-25 04:00:00', 'UTC'));
    $this->resetHttp();
    $bluesky(12, 103);
    syncInsights($channel);

    expect((int) $this->storedDay($channel, '2026-11-25')->engagement)->toBe(10)
        ->and((int) $this->storedDay($channel, '2026-11-24')->engagement)->toBe(5);
});

it('leaves out test posts and posts older than the platform window', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-24 04:00:00', 'UTC'));

    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);
    $this->publishedTarget($channel, '111', '2026-11-20 02:00:00');
    $this->publishedTarget($channel, '222', '2026-11-20 02:00:00', livemode: false);
    $this->publishedTarget($channel, '333', '2026-09-01 02:00:00');

    Http::fake([
        'api.x.com/2/users/me*' => Http::response(['data' => ['public_metrics' => ['followers_count' => 9]]]),
        'api.x.com/2/tweets*' => Http::response(['data' => [['id' => '111', 'public_metrics' => ['impression_count' => 50, 'like_count' => 1]]]]),
    ]);

    syncInsights($channel);

    $asked = Http::recorded(fn (Request $request) => str_contains($request->url(), '/tweets'))->first()[0]->data()['ids'];

    expect($asked)->toBe('111')
        ->and(DB::table('post_metrics_daily')->count())->toBe(1);
});

it('leaves out a Facebook post the platform no longer knows', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-24 04:00:00', 'UTC'));

    $channel = $this->insightsChannel($this->team, 'facebook', ['external_id' => '1001', 'kind' => 'page']);
    $kept = $this->publishedTarget($channel, '1001_1', '2026-11-23 02:00:00');
    $this->publishedTarget($channel, '1001_gone', '2026-11-22 02:00:00');

    Http::fake(function (Request $request) {
        $url = urldecode($request->url());

        return match (true) {
            str_contains($url, '/insights?') => Http::response(['data' => []]),
            str_contains($url, 'ids=') => Http::response(['error' => ['message' => 'The ids query parameter is deprecated in v26.0+.', 'code' => 100]], 500),
            str_contains($url, '/1001_gone?') => Http::response(['error' => ['message' => 'Unsupported get request', 'code' => 100, 'error_subcode' => 33]], 400),
            str_contains($url, '/1001_1?') => Http::response(['id' => '1001_1', ...facebookPost(40, 2, 3)]),
            default => Http::response(['followers_count' => 1]),
        };
    });

    expect(syncInsights($channel)->status)->toBe(InsightsSyncState::OK)
        ->and(DB::table('post_metrics_daily')->pluck('post_target_id')->all())->toBe([$kept->id]);
});

it('waits when the platform limits requests, and keeps what it already stored', function () {
    $this->freezeSecond();

    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);
    $this->channelDay($channel, now()->subDay()->format('Y-m-d'), ['followers' => 5]);

    Http::fake(['api.x.com/*' => Http::response(['title' => 'Too Many Requests'], 429, ['Retry-After' => '1800'])]);

    $state = syncInsights($channel);

    expect($state->status)->toBe(InsightsSyncState::RATE_LIMITED)
        ->and($state->retry_at->getTimestamp())->toBe(now()->addSeconds(1800)->getTimestamp())
        ->and($state->last_synced_at)->toBeNull()
        ->and(DB::table('channel_metrics_daily')->count())->toBe(1)
        // Nothing about the channel itself changed.
        ->and($channel->fresh()->status)->toBe(ChannelStatus::Active);

    Queue::fake();

    // Neither the hourly run nor "Refresh now" calls the platform before it allows.
    $this->artisan('insights:sync')->assertSuccessful();
    $result = app(RequestInsightsSync::class)->handle($this->team);

    Queue::assertNothingPushed();
    expect($result)->toBe(['queued' => 0, 'waiting' => 1]);
});

it('treats a channel connected without the insights permission as "reconnect to enable", not as an error', function () {
    $channel = $this->insightsChannel($this->team, 'facebook', [
        'external_id' => '1001', 'kind' => 'page',
        'scopes' => ['pages_show_list', 'pages_manage_posts', 'pages_read_engagement'],
    ]);

    // Known from the grant: the platform is not even asked.
    Http::fake();

    expect(app(MetricsSources::class)->availability($channel))->toBe(MetricsSources::MISSING_SCOPE)
        ->and(app(MetricsSources::class)->missingScopes($channel))->toBe(['read_insights'])
        ->and(syncInsights($channel)->status)->toBe(InsightsSyncState::MISSING_SCOPE)
        ->and($channel->fresh()->status)->toBe(ChannelStatus::Active);

    Http::assertNothingSent();

    // With the permission granted, the channel is read.
    $channel->forceFill(['scopes' => [...$channel->scopes, 'read_insights']])->save();

    expect(app(MetricsSources::class)->availability($channel->fresh()))->toBe(MetricsSources::READY);
});

it('learns from the platform that a permission is missing when the grant is unknown', function () {
    $channel = $this->insightsChannel($this->team, 'facebook', ['external_id' => '1001', 'kind' => 'page']);

    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => '(#10) This endpoint requires the read_insights permission', 'code' => 10]], 403)]);

    $state = syncInsights($channel);

    expect($state->status)->toBe(InsightsSyncState::MISSING_SCOPE)
        // Publishing is not touched: the channel stays active.
        ->and($channel->fresh()->status)->toBe(ChannelStatus::Active)
        ->and(DB::table('channel_metrics_daily')->count())->toBe(0);
});

it('does nothing for a workspace whose plan has no insights', function () {
    $this->insightsPlan($this->team, false);
    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);

    Http::fake();
    Queue::fake();

    syncInsights($channel);
    $this->artisan('insights:sync')->assertSuccessful();

    Http::assertNothingSent();
    Queue::assertNothingPushed();

    expect(InsightsSyncState::query()->count())->toBe(0)
        ->and(fn () => app(RequestInsightsSync::class)->handle($this->team))->toThrow(FeatureNotInPlan::class);
});

it('queues the daily sync only for channels that are due and can be read', function () {
    $this->freezeSecond();
    Queue::fake();

    $due = $this->insightsChannel($this->team, 'x', ['external_id' => '1']);
    $stale = $this->insightsChannel($this->team, 'x', ['external_id' => '2']);
    $fresh = $this->insightsChannel($this->team, 'x', ['external_id' => '3']);
    $justFailed = $this->insightsChannel($this->team, 'x', ['external_id' => '4']);
    $this->insightsChannel($this->team, 'x', ['external_id' => '5', 'status' => ChannelStatus::ReconnectRequired]);
    $this->insightsChannel($this->team, 'x', ['external_id' => '6', 'status' => ChannelStatus::Disconnected, 'disconnected_at' => now()]);
    // No metrics source, and a personal LinkedIn profile.
    $this->insightsChannel($this->team, 'telegram', ['external_id' => '-100']);
    $this->insightsChannel($this->team, 'linkedin', ['external_id' => 'urn:li:person:abc']);

    $state = fn ($channel, array $values) => InsightsSyncState::query()->create(['channel_id' => $channel->id, 'team_id' => $this->team->id, 'platform' => 'x'])->forceFill($values)->save();

    $state($stale, ['last_synced_at' => now()->subHours(21), 'last_attempt_at' => now()->subHours(21)]);
    $state($fresh, ['last_synced_at' => now()->subHours(3), 'last_attempt_at' => now()->subHours(3)]);
    $state($justFailed, ['last_attempt_at' => now()->subMinutes(10)]);

    $this->artisan('insights:sync')->expectsOutputToContain('Queued 2 insights sync(s).')->assertSuccessful();

    Queue::assertPushed(SyncChannelInsightsJob::class, 2);
    Queue::assertPushed(SyncChannelInsightsJob::class, fn (SyncChannelInsightsJob $job) => $job->channelId === $due->id);
    Queue::assertPushed(SyncChannelInsightsJob::class, fn (SyncChannelInsightsJob $job) => $job->channelId === $stale->id);
});

it('lets "Refresh now" queue a channel once per cooldown', function () {
    $this->freezeSecond();
    Queue::fake();

    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '1']);
    $this->insightsChannel($this->team, 'telegram', ['external_id' => '-100']);

    $action = app(RequestInsightsSync::class);

    expect($action->handle($this->team))->toBe(['queued' => 1, 'waiting' => 0])
        ->and($action->handle($this->team))->toBe(['queued' => 0, 'waiting' => 1]);

    $this->travel(16)->minutes();

    expect($action->handle($this->team))->toBe(['queued' => 1, 'waiting' => 0]);

    Queue::assertPushed(SyncChannelInsightsJob::class, 2);
    Queue::assertPushed(SyncChannelInsightsJob::class, fn (SyncChannelInsightsJob $job) => $job->channelId === $channel->id && $job->uniqueId() === $channel->id);
});

it('runs the sync from the job and is on the schedule', function () {
    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);

    Http::fake(['api.x.com/2/users/me*' => Http::response(['data' => ['public_metrics' => ['followers_count' => 77]]])]);

    (new SyncChannelInsightsJob($channel->id))->handle(app(SyncChannelInsights::class));
    (new SyncChannelInsightsJob('00000000-0000-0000-0000-000000000000'))->handle(app(SyncChannelInsights::class));

    expect((int) DB::table('channel_metrics_daily')->where('channel_id', $channel->id)->value('followers'))->toBe(77);

    $this->artisan('schedule:list')->expectsOutputToContain('insights:sync')->assertSuccessful();
});
