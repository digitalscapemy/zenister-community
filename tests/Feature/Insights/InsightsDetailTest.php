<?php

use App\Enums\PostTargetStatus;
use App\Enums\TeamRole;
use App\Insights\DateRange;
use App\Insights\InsightsReport;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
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
    $this->range = DateRange::resolve('7d', null, null, 'Asia/Kuala_Lumpur');
});

/** Store a post day as the sync would. */
function postDay(PostTarget $target, string $day, array $values): void
{
    DB::table('post_metrics_daily')->insert([
        'post_target_id' => $target->id, 'day' => $day, 'team_id' => $target->team_id, 'channel_id' => $target->channel_id,
        'impressions' => null, 'reach' => null, 'engagement' => null, 'clicks' => null, 'video_views' => null,
        'breakdown' => null, 'synced_at' => now(),
        ...$values,
    ]);
}

it('gives one post with its numbers day by day', function () {
    $channel = $this->insightsChannel($this->team, 'youtube', ['external_id' => 'UC1', 'name' => 'Ada']);
    $target = $this->publishedTarget($channel, 'v1', '2026-11-20 03:00:00', "A  video\nabout tea");

    postDay($target, '2026-11-21', ['impressions' => 300, 'engagement' => 20, 'video_views' => 300]);
    postDay($target, '2026-11-20', ['impressions' => 120, 'engagement' => 8, 'video_views' => 120]);
    postDay($target, '2026-11-22', ['impressions' => 340, 'engagement' => 26, 'video_views' => 340]);
    $this->latestMetrics($target, ['impressions' => 340, 'engagement' => 26, 'video_views' => 340, 'breakdown' => ['likes' => 20, 'comments' => 6]]);
    $this->actingAs($this->user);

    $this->getJson("/app/insights/posts/{$target->id}")
        ->assertOk()
        ->assertJsonPath('post.id', $target->id)
        ->assertJsonPath('post.post_id', $target->post_id)
        ->assertJsonPath('post.channel_id', $channel->id)
        ->assertJsonPath('post.platform', 'youtube')
        ->assertJsonPath('post.text', 'A video about tea')
        ->assertJsonPath('post.permalink', 'https://example.test/v1')
        ->assertJsonPath('post.metrics.impressions', 340)
        ->assertJsonPath('post.metrics.reach', null)
        ->assertJsonPath('post.breakdown', ['likes' => 20, 'comments' => 6])
        // Oldest first; what nobody reported stays null.
        ->assertJsonPath('post.daily', [
            ['date' => '2026-11-20', 'impressions' => 120, 'reach' => null, 'engagement' => 8, 'clicks' => null, 'video_views' => 120],
            ['date' => '2026-11-21', 'impressions' => 300, 'reach' => null, 'engagement' => 20, 'clicks' => null, 'video_views' => 300],
            ['date' => '2026-11-22', 'impressions' => 340, 'reach' => null, 'engagement' => 26, 'clicks' => null, 'video_views' => 340],
        ]);

    // The same days as CSV.
    $csv = $this->get("/app/insights/export.csv?report=post&post={$target->id}");

    $csv->assertOk();

    expect(explode("\n", trim($csv->streamedContent())))->toBe([
        'date,impressions,reach,engagement,clicks,video_views',
        '2026-11-20,120,,8,,120',
        '2026-11-21,300,,20,,300',
        '2026-11-22,340,,26,,340',
    ]);
});

it('finds only published posts of this workspace', function () {
    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);
    $draft = $this->publishedTarget($channel, '1', '2026-11-20 03:00:00');
    $draft->forceFill(['status' => PostTargetStatus::Failed])->save();
    $test = $this->publishedTarget($channel, '2', '2026-11-20 03:00:00', 'Test post', false);

    [$stranger, $theirs] = $this->workspace();
    $this->insightsPlan($theirs);
    $foreign = $this->publishedTarget($this->insightsChannel($theirs, 'x', ['external_id' => '77']), '3', '2026-11-20 03:00:00');
    $this->actingAs($this->user);

    foreach ([$draft->id, $test->id, $foreign->id, '00000000-0000-0000-0000-000000000000', 'not-an-id'] as $id) {
        $this->getJson("/app/insights/posts/{$id}")->assertNotFound();
        $this->get("/app/insights/export.csv?report=post&post={$id}")->assertNotFound();
    }

    $this->get('/app/insights/export.csv?report=post')->assertNotFound();

    expect(app(InsightsReport::class)->post($this->team, $foreign->id))->toBeNull();

    $this->actingAs($stranger)->getJson("/app/insights/posts/{$foreign->id}")->assertOk()->assertJsonPath('post.daily', []);
    $this->actingAs($stranger)->getJson("/app/insights/posts/{$foreign->id}?workspace={$this->team->slug}")->assertForbidden();
});

it('needs insights in the plan for the post detail', function () {
    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);
    $target = $this->publishedTarget($channel, '1', '2026-11-20 03:00:00');
    $this->insightsPlan($this->team, false);
    $this->actingAs($this->user);

    $this->getJson("/app/insights/posts/{$target->id}")->assertStatus(402);
});

it('gives the followers of each channel day by day for the growth charts', function () {
    $x = $this->insightsChannel($this->team, 'x', ['external_id' => '42', 'name' => 'Ada']);
    $business = $this->insightsChannel($this->team, 'google_business', ['external_id' => 'loc-1', 'name' => 'Shop']);

    $this->channelDay($x, '2026-11-17', ['followers' => 900]);
    $this->channelDay($x, '2026-11-19', ['followers' => 940, 'impressions' => 10]);
    $this->channelDay($x, '2026-11-22', ['followers' => 925]);
    $this->channelDay($x, '2026-11-23', ['impressions' => 30]);
    // Google Business reports no followers at all.
    $this->channelDay($business, '2026-11-20', ['impressions' => 80]);
    $this->actingAs($this->user);

    $series = app(InsightsReport::class)->followerSeries($this->team, $this->range);

    expect($series)->toHaveCount(1)
        ->and($series[0]['channel_id'])->toBe($x->id)
        // The first and the last day that were read inside the range.
        ->and($series[0]['first'])->toBe(940)
        ->and($series[0]['last'])->toBe(925)
        ->and($series[0]['change'])->toBe(-15)
        ->and($series[0]['points'])->toHaveCount(7)
        // A day that was not read is null, not the day before repeated.
        ->and(array_column($series[0]['points'], 'followers', 'date'))->toBe([
            '2026-11-18' => null, '2026-11-19' => 940, '2026-11-20' => null, '2026-11-21' => null,
            '2026-11-22' => 925, '2026-11-23' => null, '2026-11-24' => null,
        ]);

    $this->get('/app/insights?view=channels&range=7d')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('follower_series', 1)
        ->where('follower_series.0.channel_id', $x->id)
        ->where('follower_series.0.change', -15)
        ->where('best_time', null));

    // One channel, or another view: the charts are not drawn, so not sent.
    $this->get("/app/insights?view=channels&range=7d&channel={$x->id}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('follower_series', []));
    $this->get('/app/insights?range=7d')->assertOk()->assertInertia(fn (Assert $page) => $page->where('follower_series', []));

    $lines = explode("\n", trim($this->get('/app/insights/export.csv?report=followers&range=7d')->streamedContent()));

    expect($lines[0])->toBe('date,Ada')
        ->and($lines)->toHaveCount(8)
        ->and($lines[1])->toBe('2026-11-18,')
        ->and($lines[2])->toBe('2026-11-19,940');
});

it('tells where a channel\'s history starts and whether the platform keeps any', function () {
    $x = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);
    $youtube = $this->insightsChannel($this->team, 'youtube', ['external_id' => 'UC1']);
    $fresh = $this->insightsChannel($this->team, 'bluesky', ['external_id' => 'did:plc:ada']);

    // The X account was connected before, under another row.
    $old = $this->insightsChannel($this->team, 'x', ['external_id' => '42', 'disconnected_at' => now()->subDays(20)]);

    $this->channelDay($old, '2026-10-02', ['followers' => 800]);
    $this->channelDay($x, '2026-11-12', ['followers' => 900]);
    $this->channelDay($x, '2026-11-20', ['followers' => 950]);
    $this->channelDay($youtube, '2026-09-01', ['impressions' => 5]);

    $channels = collect(app(InsightsReport::class)->channels($this->team))->keyBy('id');

    expect($channels)->toHaveCount(3)
        // X keeps no daily history: its numbers start with the first sync, here under the old row.
        ->and($channels[$x->id]['history_days'])->toBe(0)
        ->and($channels[$x->id]['first_day'])->toBe('2026-10-02')
        ->and($channels[$youtube->id]['history_days'])->toBe(365)
        ->and($channels[$youtube->id]['first_day'])->toBe('2026-09-01')
        ->and($channels[$youtube->id]['notes']['impressions'])->toBe('Video views.')
        ->and($channels[$fresh->id]['history_days'])->toBe(0)
        ->and($channels[$fresh->id]['first_day'])->toBeNull();
});
