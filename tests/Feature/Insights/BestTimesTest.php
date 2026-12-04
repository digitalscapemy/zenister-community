<?php

use App\Connectors\ConnectorCatalog;
use App\Enums\TeamRole;
use App\Insights\BestTimes;
use App\Insights\MetricsSources;
use App\Models\Channel;
use App\Models\QueueSlot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Insights\SeedsInsights;

uses(SeedsInsights::class);

beforeEach(function () {
    $this->withoutVite();

    [$this->user, $this->team] = $this->workspace(TeamRole::Owner);
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->insightsPlan($this->team);
    $this->actingAs($this->user);

    // Noon on Tuesday 24 November in Kuala Lumpur (UTC+8).
    $this->travelTo(CarbonImmutable::parse('2026-11-24 04:00:00', 'UTC'));
    $this->zone = 'Asia/Kuala_Lumpur';
    $this->serial = 0;
});

/** A published post with an engagement number (null = not synced yet). */
function postAt($test, Channel $channel, string $utc, ?int $engagement, bool $livemode = true): void
{
    $target = $test->publishedTarget($channel, 'p'.(++$test->serial), $utc, 'A post', $livemode);

    if ($engagement !== null) {
        $test->latestMetrics($target, ['engagement' => $engagement]);
    }
}

/**
 * Twelve posts on one channel: three on Tuesday 09:00 that did well, three
 * on Friday 20:00 that did badly, six alone in their hour.
 */
function seedBestTimes($test): Channel
{
    $channel = $test->insightsChannel($test->team, 'x', ['external_id' => '42', 'name' => 'Ada']);

    foreach (['2026-11-17', '2026-11-10', '2026-11-03'] as $tuesday) {
        postAt($test, $channel, "{$tuesday} 01:00:00", 100);
    }

    foreach (['2026-11-20', '2026-11-13', '2026-11-06'] as $friday) {
        postAt($test, $channel, "{$friday} 12:00:00", 10);
    }

    foreach (['2026-11-16 02:00:00', '2026-11-18 03:00:00', '2026-11-19 04:00:00', '2026-11-14 05:00:00', '2026-11-15 06:00:00', '2026-11-09 07:00:00'] as $at) {
        postAt($test, $channel, $at, 40);
    }

    $test->actingAs($test->user);

    return $channel;
}

it('says there are not enough posts instead of drawing a heatmap', function () {
    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);
    $best = app(BestTimes::class);

    $none = $best->report($this->team, $this->zone);

    expect($none['enough'])->toBeFalse()
        ->and($none['reason'])->toBe('no_posts')
        ->and($none['cells'])->toBe([])
        ->and($none['top'])->toBe([])
        ->and($none['minimum'])->toBe(['posts' => 10, 'cell_posts' => 2])
        // The last 90 days, up to the last day whose posts have settled.
        ->and($none['window'])->toBe(['from' => '2026-08-27', 'to' => '2026-11-22', 'days' => 88]);

    postAt($this, $channel, '2026-11-17 01:00:00', null);
    postAt($this, $channel, '2026-11-18 01:00:00', null);

    $unsynced = $best->report($this->team, $this->zone);

    expect($unsynced['reason'])->toBe('no_numbers')->and($unsynced['posts'])->toBe(2)->and($unsynced['measured'])->toBe(0);

    foreach (range(1, 9) as $day) {
        postAt($this, $channel, sprintf('2026-11-%02d 01:00:00', $day), 50);
    }

    $few = $best->report($this->team, $this->zone);

    // Nine measured posts, ten needed: no cells, nothing ranked.
    expect($few['enough'])->toBeFalse()
        ->and($few['reason'])->toBe('too_few')
        ->and($few['posts'])->toBe(11)
        ->and($few['measured'])->toBe(9)
        ->and($few['cells'])->toBe([])
        ->and($few['top'])->toBe([]);
});

it('scores each weekday and hour in the workspace timezone against the usual post', function () {
    seedBestTimes($this);

    $report = app(BestTimes::class)->report($this->team, $this->zone);

    expect($report['enough'])->toBeTrue()
        ->and($report['reason'])->toBeNull()
        ->and($report['posts'])->toBe(12)
        ->and($report['measured'])->toBe(12)
        ->and($report['typical'])->toBe(47.5)
        ->and($report['cells'])->toHaveCount(8);

    $cells = collect($report['cells'])->keyBy(fn (array $cell) => "{$cell['weekday']}-{$cell['hour']}");

    // 01:00 UTC on a Tuesday is Tuesday 09:00 in Kuala Lumpur.
    expect($cells['2-9'])->toBe(['weekday' => 2, 'hour' => 9, 'posts' => 3, 'engagement' => 100.0, 'score' => 2.11, 'enough' => true])
        ->and($cells['5-20'])->toBe(['weekday' => 5, 'hour' => 20, 'posts' => 3, 'engagement' => 10.0, 'score' => 0.21, 'enough' => true])
        // One post in an hour is shown, and never called a best time.
        ->and($cells['1-10'])->toBe(['weekday' => 1, 'hour' => 10, 'posts' => 1, 'engagement' => 40.0, 'score' => 0.84, 'enough' => false])
        // Monday first, then by hour.
        ->and(array_key_first($cells->all()))->toBe('1-10');

    // Only cells with enough posts that beat the usual post.
    expect($report['top'])->toBe([['weekday' => 2, 'hour' => 9, 'posts' => 3, 'engagement' => 100.0, 'score' => 2.11]]);
});

it('compares every post with its own channel, so a big channel does not decide', function () {
    $small = seedBestTimes($this);
    $big = $this->insightsChannel($this->team, 'tiktok', ['external_id' => 'tt-1']);

    // Ten Mondays at 08:00, every post the same: huge numbers, nothing special for that channel.
    foreach (['2026-11-16', '2026-11-09', '2026-11-02', '2026-10-26', '2026-10-19', '2026-10-12', '2026-10-05', '2026-09-28', '2026-09-21', '2026-09-14'] as $monday) {
        postAt($this, $big, "{$monday} 00:00:00", 5000);
    }

    $all = app(BestTimes::class)->report($this->team, $this->zone);
    $monday = collect($all['cells'])->first(fn (array $cell) => $cell['weekday'] === 1 && $cell['hour'] === 8);

    expect($monday)->toBe(['weekday' => 1, 'hour' => 8, 'posts' => 10, 'engagement' => 5000.0, 'score' => 1.0, 'enough' => true])
        ->and($all['top'])->toHaveCount(1)
        ->and($all['top'][0]['weekday'])->toBe(2)
        ->and($all['top'][0]['hour'])->toBe(9);

    // One channel at a time.
    $only = app(BestTimes::class)->report($this->team, $this->zone, [$big->id]);

    expect($only['posts'])->toBe(10)->and($only['cells'])->toHaveCount(1)->and($only['top'])->toBe([]);

    expect(app(BestTimes::class)->report($this->team, $this->zone, [$small->id])['posts'])->toBe(12);
});

it('leaves out posts that are too fresh, test posts, other workspaces and days before the plan', function () {
    $channel = seedBestTimes($this);

    // Yesterday: its numbers are still moving.
    postAt($this, $channel, '2026-11-23 01:00:00', 9000);
    // A test-mode post.
    postAt($this, $channel, '2026-11-17 01:00:00', 9000, false);
    // Older than the 90 days that are read.
    postAt($this, $channel, '2026-08-01 01:00:00', 9000);

    [, $theirs] = $this->workspace();
    postAt($this, $this->insightsChannel($theirs, 'x', ['external_id' => '77']), '2026-11-17 01:00:00', 9000);

    $report = app(BestTimes::class)->report($this->team, $this->zone);

    expect($report['posts'])->toBe(12)->and($report['typical'])->toBe(47.5);

    // A plan that only reaches back to 12 November: fewer posts, too few to rank.
    $short = app(BestTimes::class)->report($this->team, $this->zone, null, '2026-11-12');

    expect($short['window']['from'])->toBe('2026-11-12')
        ->and($short['posts'])->toBe(8)
        ->and($short['enough'])->toBeFalse()
        ->and($short['reason'])->toBe('too_few');
});

it('sends the best times only to the view that draws them', function () {
    $channel = seedBestTimes($this);

    $this->get('/app/insights?view=best_time')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('view', 'best_time')
        ->where('best_time.enough', true)
        ->where('best_time.top.0.weekday', 2)
        ->where('best_time.top.0.hour', 9)
        ->has('best_time.cells', 8)
        ->where('follower_series', []));

    $this->get("/app/insights?view=best_time&channel={$channel->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('filters.channel', $channel->id)
        ->where('best_time.posts', 12));

    $this->get('/app/insights')->assertOk()->assertInertia(fn (Assert $page) => $page->where('best_time', null));
});

it('turns best times into queue slots of a channel, next to the ones it has', function () {
    $channel = seedBestTimes($this);
    QueueSlot::query()->create(['team_id' => $this->team->id, 'channel_id' => $channel->id, 'weekday' => 1, 'local_time' => '08:30']);

    $url = '/app/insights/best-time/slots';
    $cells = [['weekday' => 2, 'hour' => 9]];

    $this->postJson($url, ['channel' => $channel->id, 'source' => null, 'cells' => $cells])
        ->assertOk()
        ->assertExactJson([
            'channel_id' => $channel->id,
            'slots' => [['weekday' => 1, 'time' => '08:30'], ['weekday' => 2, 'time' => '09:00']],
            'added' => 1,
            'already' => 0,
        ]);

    // Again: nothing doubles.
    $this->postJson($url, ['channel' => $channel->id, 'cells' => $cells])->assertOk()->assertJsonPath('added', 0)->assertJsonPath('already', 1);

    expect(QueueSlot::query()->where('channel_id', $channel->id)->count())->toBe(2);

    // "Replace": the week is these times only.
    $this->postJson($url, ['channel' => $channel->id, 'source' => $channel->id, 'cells' => $cells, 'replace' => true])
        ->assertOk()
        ->assertJsonPath('slots', [['weekday' => 2, 'time' => '09:00']]);

    $this->assertDatabaseHas('audit_logs', ['action' => 'channel.queue_slots_updated']);
});

it('only accepts times the report names, on a channel of this workspace', function () {
    $channel = seedBestTimes($this);
    $url = '/app/insights/best-time/slots';

    // Friday 20:00 has posts, but it is not a best time; Sunday 03:00 has none.
    foreach ([['weekday' => 5, 'hour' => 20], ['weekday' => 7, 'hour' => 3]] as $cell) {
        $this->postJson($url, ['channel' => $channel->id, 'cells' => [$cell]])->assertStatus(422)->assertJsonValidationErrors('cells');
    }

    $this->postJson($url, ['channel' => $channel->id, 'cells' => []])->assertStatus(422);
    $this->postJson($url, ['channel' => $channel->id, 'cells' => [['weekday' => 8, 'hour' => 25]]])->assertStatus(422);

    [, $theirs] = $this->workspace();
    $foreign = $this->insightsChannel($theirs, 'x', ['external_id' => '77']);
    $this->actingAs($this->user);

    $this->postJson($url, ['channel' => $foreign->id, 'cells' => [['weekday' => 2, 'hour' => 9]]])->assertNotFound();
    $this->postJson($url, ['channel' => $channel->id, 'source' => $foreign->id, 'cells' => [['weekday' => 2, 'hour' => 9]]])->assertStatus(422)->assertJsonValidationErrors('source');

    expect(QueueSlot::query()->count())->toBe(0);
});

it('needs the permission to configure channels, and insights in the plan', function () {
    $channel = seedBestTimes($this);
    $url = '/app/insights/best-time/slots';
    $body = ['channel' => $channel->id, 'cells' => [['weekday' => 2, 'hour' => 9]]];

    $viewer = User::factory()->create();
    $this->team->members()->attach($viewer, ['role' => TeamRole::Viewer->value]);
    $viewer->switchTeam($this->team);

    $this->actingAs($viewer->fresh())->postJson($url, $body)->assertForbidden();

    expect(QueueSlot::query()->count())->toBe(0);

    $this->insightsPlan($this->team, false);

    $this->actingAs($this->user)->postJson($url, $body)->assertStatus(402);
});

it('exports the best-time table as CSV', function () {
    seedBestTimes($this);

    $response = $this->get('/app/insights/export.csv?report=best_time');

    $response->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=zenister-insights-best-time-2026-08-27-to-2026-11-22.csv');

    $lines = explode("\n", trim($response->streamedContent()));

    expect($lines[0])->toBe('weekday,hour,posts,average_engagement,compared_with_usual,enough_posts,best_time_rank')
        ->and($lines)->toHaveCount(9)
        ->and($lines[1])->toBe('Monday,10:00,1,40,0.84,no,')
        ->and($lines)->toContain('Tuesday,09:00,3,100,2.11,yes,1')
        ->and($lines)->toContain('Friday,20:00,3,10,0.21,yes,');
});

it('says so in the CSV when there are too few posts', function () {
    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);
    postAt($this, $channel, '2026-11-17 01:00:00', 100);
    $this->actingAs($this->user);

    $lines = explode("\n", trim($this->get('/app/insights/export.csv?report=best_time')->streamedContent()));

    expect($lines)->toHaveCount(2)
        ->and($lines[1])->toBe('"Not enough posts yet: 1 with an engagement number, 10 needed."');
});

it('claims insights in the catalog only for platforms that have a metrics source', function () {
    $sources = app(MetricsSources::class);

    foreach (app(ConnectorCatalog::class)->all() as $platform => $definition) {
        expect($definition->supports('insights'))->toBe($sources->has($platform), $platform)
            ->and(isset($definition->scopes['insights']) && ! $sources->has($platform))->toBeFalse($platform);
    }
});
