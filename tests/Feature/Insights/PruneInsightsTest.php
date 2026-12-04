<?php

use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Insights\InsightsHistory;
use App\Models\Channel;
use App\Models\Plan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Insights\SeedsInsights;

uses(SeedsInsights::class);

beforeEach(function () {
    [$this->user, $this->team] = $this->workspace();
    $this->travelTo(CarbonImmutable::parse('2026-11-24 04:00:00', 'UTC'));

    // Only the plans a test makes decide how long rows are kept.
    foreach (Plan::query()->get() as $plan) {
        $entitlements = $plan->entitlements;
        unset($entitlements[Limit::InsightsHistoryDays->value]);
        $plan->forceFill(['entitlements' => $entitlements])->save();
    }

    app(Entitlements::class)->flush();
    app(InsightsHistory::class)->flush();
});

function historyPlan(?int $days): void
{
    Plan::factory()->withEntitlements([Limit::InsightsHistoryDays->value => $days])->create();
}

/** A post day, for a target that need not exist (the table has no foreign key to it). */
function oldPostDay(Channel $channel, string $day): void
{
    DB::table('post_metrics_daily')->insert([
        'post_target_id' => (string) Str::uuid(), 'day' => $day, 'team_id' => $channel->team_id, 'channel_id' => $channel->id,
        'impressions' => 1, 'synced_at' => now(),
    ]);
}

it('deletes daily rows older than the longest plan history plus the margin', function () {
    historyPlan(90);
    historyPlan(365);

    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);
    [, $other] = $this->workspace();
    $theirs = $this->insightsChannel($other, 'x', ['external_id' => '77']);

    // 395 days are kept: everything before 25 October 2025 goes.
    foreach ([$channel, $theirs] as $one) {
        $this->channelDay($one, '2025-10-24', ['impressions' => 1]);
        $this->channelDay($one, '2025-10-25', ['impressions' => 2]);
        $this->channelDay($one, '2026-11-23', ['impressions' => 3]);
        $this->channelDay($one, '2024-01-01', ['impressions' => 4]);
        oldPostDay($one, '2025-10-24');
        oldPostDay($one, '2025-10-25');
        oldPostDay($one, '2023-06-30');
    }

    $this->artisan('insights:prune', ['--dry-run' => true])
        ->expectsOutputToContain('channel_metrics_daily: 4 row(s) before 2025-10-25 would be deleted.')
        ->expectsOutputToContain('Would prune 8 row(s); 395 days are kept.')
        ->assertSuccessful();

    expect(DB::table('channel_metrics_daily')->count())->toBe(8);

    $this->artisan('insights:prune')
        ->expectsOutputToContain('post_metrics_daily: 4 row(s) before 2025-10-25 deleted.')
        ->expectsOutputToContain('Pruned 8 row(s); 395 days are kept.')
        ->assertSuccessful();

    expect(DB::table('channel_metrics_daily')->orderBy('day')->pluck('day')->map(fn ($day) => substr((string) $day, 0, 10))->unique()->values()->all())->toBe(['2025-10-25', '2026-11-23'])
        ->and(DB::table('channel_metrics_daily')->count())->toBe(4)
        ->and(DB::table('post_metrics_daily')->count())->toBe(2);

    // Nothing left to do.
    $this->artisan('insights:prune')->expectsOutputToContain('Pruned 0 row(s)')->assertSuccessful();
});

it('deletes in chunks until a workspace has no old rows left', function () {
    historyPlan(30);
    config(['insights.prune_chunk' => 100]);

    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);

    // 250 old post days and one that stays: three statements for this workspace.
    foreach (range(1, 250) as $ignored) {
        oldPostDay($channel, '2026-01-15');
    }

    oldPostDay($channel, '2026-11-20');

    $statements = 0;
    DB::listen(function ($query) use (&$statements) {
        $statements += str_starts_with(strtolower($query->sql), 'delete from "post_metrics_daily"') ? 1 : 0;
    });

    $this->artisan('insights:prune')->expectsOutputToContain('post_metrics_daily: 250 row(s)')->assertSuccessful();

    expect(DB::table('post_metrics_daily')->count())->toBe(1)
        // 100 + 100 + 50 for this workspace.
        ->and($statements)->toBeGreaterThanOrEqual(3);
});

it('deletes nothing when a plan is unlimited or nobody set the limit', function () {
    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);
    $this->channelDay($channel, '2020-01-01', ['impressions' => 1]);

    $this->artisan('insights:prune')->expectsOutputToContain('Nothing pruned')->assertSuccessful();

    historyPlan(90);
    historyPlan(null);

    $this->artisan('insights:prune')->expectsOutputToContain('Nothing pruned')->assertSuccessful();

    expect(DB::table('channel_metrics_daily')->count())->toBe(1);
});

it('is on the schedule', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('insights:prune')->assertSuccessful();
});
