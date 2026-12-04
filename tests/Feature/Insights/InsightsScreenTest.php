<?php

use App\Enums\TeamRole;
use App\Jobs\Insights\SyncChannelInsightsJob;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Insights\SeedsInsights;

uses(SeedsInsights::class);

beforeEach(function () {
    $this->withoutVite();

    [$this->user, $this->team] = $this->workspace(TeamRole::Editor);
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->insightsPlan($this->team);
    $this->actingAs($this->user);

    $this->travelTo(CarbonImmutable::parse('2026-11-24 04:00:00', 'UTC'));
});

/** A workspace with one channel that has numbers and two posts. */
function seedScreen($test): array
{
    $channel = $test->insightsChannel($test->team, 'x', ['external_id' => '42', 'name' => 'Ada']);

    $test->channelDay($channel, '2026-11-22', ['impressions' => 400, 'engagement' => 30, 'followers' => 990]);
    $test->channelDay($channel, '2026-11-23', ['impressions' => 600, 'engagement' => 50, 'followers' => 1000]);
    $test->channelDay($channel, '2026-10-20', ['impressions' => 500, 'engagement' => 20, 'followers' => 900]);

    $first = $test->publishedTarget($channel, '1', '2026-11-22 03:00:00', '=SUM(A1) launch');
    $second = $test->publishedTarget($channel, '2', '2026-11-23 03:00:00', 'Second post');

    $test->latestMetrics($first, ['impressions' => 700, 'engagement' => 60, 'breakdown' => ['likes' => 55, 'comments' => 5]]);
    $test->latestMetrics($second, ['impressions' => 300, 'engagement' => 20]);

    return [$channel, $first, $second];
}

it('shows the overview with totals, the previous period and top posts', function () {
    [$channel, $first, $second] = seedScreen($this);

    $this->get('/app/insights')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('insights')
        ->where('locked', false)
        ->where('view', 'overview')
        ->where('range.preset', '30d')
        ->where('range.from', '2026-10-26')
        ->where('range.to', '2026-11-24')
        ->where('range.previous_from', '2026-09-26')
        ->where('range.timezone', 'Asia/Kuala_Lumpur')
        ->where('filters', ['channel' => null, 'sort' => 'published_at', 'q' => ''])
        ->has('channels', 1)
        ->where('channels.0.id', $channel->id)
        ->where('channels.0.status', 'pending')
        ->where('connected_channels', 1)
        ->where('summary.totals', ['impressions' => 1000, 'reach' => null, 'engagement' => 80, 'clicks' => null, 'followers' => 1000])
        ->where('summary.previous.impressions', 500)
        ->where('summary.follower_change', 100)
        ->where('summary.posts_published', 2)
        ->has('summary.daily', 30)
        ->has('channel_rows', 1)
        ->where('posts.total', 2)
        ->where('posts.data.0.id', $second->id)
        // Top posts: by engagement.
        ->where('top_posts.0.id', $first->id)
        ->has('top_posts', 2));
});

it('takes the view, range, channel, sort and search from the address', function () {
    [$channel, $first] = seedScreen($this);
    $foreign = $this->insightsChannel($this->workspace()[1], 'x', ['external_id' => '99']);
    $this->actingAs($this->user);

    $this->get("/app/insights?view=posts&range=7d&channel={$channel->id}&sort=impressions&q=launch")
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('view', 'posts')
        ->where('range.preset', '7d')
        ->where('range.days', 7)
        ->where('filters', ['channel' => $channel->id, 'sort' => 'impressions', 'q' => 'launch'])
        ->where('posts.total', 1)
        ->where('posts.data.0.id', $first->id));

    // Another workspace's channel, a made-up view and a made-up sort are ignored.
    $this->get("/app/insights?view=secrets&channel={$foreign->id}&sort=drop&range=custom&from=2026-11-20&to=2026-11-22")
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('view', 'overview')
        ->where('filters.channel', null)
        ->where('filters.sort', 'published_at')
        ->where('range.preset', 'custom')
        ->where('range.days', 3)
        ->where('summary.totals.impressions', 400));
});

it('never shows another workspace\'s numbers', function () {
    seedScreen($this);

    [$stranger, $theirs] = $this->workspace();
    $this->insightsPlan($theirs);
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();

    $this->actingAs($stranger)->get('/app/insights')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('channels', 0)
        ->where('connected_channels', 0)
        ->where('summary.totals.impressions', null)
        ->where('posts.total', 0));

    $this->actingAs($stranger)->get("/app/insights?workspace={$this->team->slug}")->assertForbidden();
});

it('says so when insights are not in the plan, and reads nothing', function () {
    seedScreen($this);
    $this->insightsPlan($this->team, false);

    $this->get('/app/insights')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('insights')
        ->where('locked', true)
        ->missing('summary')
        ->missing('channels'));

    $this->get('/app/insights/export.csv')->assertStatus(402);
    $this->postJson('/app/insights/refresh')->assertStatus(402);
});

it('exports the current view as CSV with empty cells for what was not reported', function () {
    [$channel] = seedScreen($this);

    $overview = $this->get('/app/insights/export.csv?range=7d');

    $overview->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertHeader('Content-Disposition', 'attachment; filename=zenister-insights-overview-2026-11-18-to-2026-11-24.csv');

    $lines = explode("\n", trim($overview->streamedContent()));

    expect($lines[0])->toBe('date,impressions,reach,engagement,clicks,followers,posts_published')
        ->and($lines)->toHaveCount(8)
        // Reach and clicks were never reported: empty, not 0.
        ->and($lines[5])->toBe('2026-11-22,400,,30,,990,1')
        ->and($lines[1])->toBe('2026-11-18,,,,,,0');

    $channels = explode("\n", trim($this->get('/app/insights/export.csv?report=channels&range=7d')->streamedContent()));

    expect($channels[0])->toBe('channel,handle,platform,followers,follower_change,posts_published,impressions,reach,engagement,engagement_rate,clicks')
        ->and($channels[1])->toStartWith('Ada,')
        ->and($channels[1])->toEndWith(',x,1000,10,2,1000,,80,0.08,');

    $posts = $this->get("/app/insights/export.csv?report=posts&range=7d&channel={$channel->id}")->streamedContent();

    expect($posts)->toContain('published_at,channel,platform,text,link,impressions,reach,engagement,clicks,video_views,likes,comments,shares,saves')
        // Text that a spreadsheet would run is made plain.
        ->toContain(",Ada,x,\"'=SUM(A1) launch\",https://example.test/1,700,,60,,,55,5,,")
        ->toContain('Second post');
});

it('lets editors refresh and export, and viewers only look', function () {
    seedScreen($this);
    Queue::fake();

    $this->postJson('/app/insights/refresh')->assertOk()->assertExactJson(['queued' => 1, 'waiting' => 0]);
    $this->postJson('/app/insights/refresh')->assertOk()->assertExactJson(['queued' => 0, 'waiting' => 1]);

    Queue::assertPushed(SyncChannelInsightsJob::class, 1);

    $viewer = User::factory()->create();
    $this->team->members()->attach($viewer, ['role' => TeamRole::Viewer->value]);
    $viewer->switchTeam($this->team);

    $this->actingAs($viewer->fresh());

    $this->get('/app/insights')->assertOk();
    $this->postJson('/app/insights/refresh')->assertForbidden();
    $this->get('/app/insights/export.csv')->assertForbidden();
});

it('needs a signed-in member', function () {
    auth()->logout();

    $this->get('/app/insights')->assertRedirect('/login');
});
