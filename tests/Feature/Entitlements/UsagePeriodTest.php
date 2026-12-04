<?php

use App\Actions\Posts\SchedulePost;
use App\Actions\Posts\UnschedulePost;
use App\Batch\BatchQuota;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Entitlements\UsageMeter;
use App\Exceptions\Batch\BatchOverPlanLimit;
use App\Models\Team;
use App\Posts\PostQuota;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

/*
|--------------------------------------------------------------------------
| A usage month is a calendar month in the workspace's timezone
|--------------------------------------------------------------------------
|
| For every metered limit: posts per month and API calls per month.
|
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->workspace();
    $this->planFor($this->team, ['posts.monthly' => 50, 'api.calls_monthly' => 100, 'connectors.allowed' => '*', 'channels.max' => 10]);

    $this->meter = app(UsageMeter::class);

    $this->in = function (string $timezone): Team {
        $this->team->forceFill(['timezone' => $timezone])->save();
        app(Entitlements::class)->flush();

        return $this->team->fresh();
    };

    $this->plan = fn () => app(Entitlements::class)->for($this->team->fresh());

    // The counter rows of the workspace, as "metric month" => used.
    $this->rows = fn (): array => DB::table('usage_counters')->where('team_id', $this->team->id)->orderBy('period_start')->get()
        ->mapWithKeys(fn ($row) => [$row->metric.' '.substr((string) $row->period_start, 0, 10) => (int) $row->used])->all();
});

it('cuts the month where the workspace is, east or west of UTC', function (string $timezone, string $instant, string $month, string $resetsAt) {
    $team = ($this->in)($timezone);
    $at = CarbonImmutable::parse($instant, 'UTC');

    expect($this->meter->periodStart($at, $team))->toBe($month)
        ->and($this->meter->periodEnd($at, $team)->utc()->toIso8601String())->toBe($resetsAt);
})->with([
    'Kuala Lumpur, already December there' => ['Asia/Kuala_Lumpur', '2026-11-30 16:00:00', '2026-12-01', '2026-12-31T16:00:00+00:00'],
    'Kuala Lumpur, a second before its midnight' => ['Asia/Kuala_Lumpur', '2026-11-30 15:59:59', '2026-11-01', '2026-11-30T16:00:00+00:00'],
    'New York, still November there' => ['America/New_York', '2026-12-01 04:59:59', '2026-11-01', '2026-12-01T05:00:00+00:00'],
    'New York, its midnight' => ['America/New_York', '2026-12-01 05:00:00', '2026-12-01', '2027-01-01T05:00:00+00:00'],
    'UTC' => ['UTC', '2026-11-30 23:59:59', '2026-11-01', '2026-12-01T00:00:00+00:00'],
]);

it('counts API calls in the workspace month', function () {
    ($this->in)('Asia/Kuala_Lumpur');

    // 30 Nov 20:00 UTC is 1 Dec 04:00 in Kuala Lumpur: a December call.
    $this->travelTo(CarbonImmutable::parse('2026-11-30 20:00:00', 'UTC'));
    ($this->plan)()->reserve(Limit::ApiCallsMonthly);

    expect(($this->rows)())->toBe(['api.calls_monthly 2026-12-01' => 1])
        ->and(($this->plan)()->used(Limit::ApiCallsMonthly))->toBe(1);

    // Still the same month a day later, in UTC's December as well.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 20:00:00', 'UTC'));
    ($this->plan)()->reserve(Limit::ApiCallsMonthly);

    expect(($this->rows)())->toBe(['api.calls_monthly 2026-12-01' => 2]);
});

it('starts a new month for API calls at the workspace midnight, not at midnight UTC', function () {
    ($this->in)('America/New_York');

    // 1 Dec 03:00 UTC is 30 Nov 22:00 in New York: still November.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 03:00:00', 'UTC'));
    ($this->plan)()->reserve(Limit::ApiCallsMonthly, 3);

    $this->travelTo(CarbonImmutable::parse('2026-12-01 05:00:00', 'UTC'));
    ($this->plan)()->reserve(Limit::ApiCallsMonthly);

    expect(($this->rows)())->toBe(['api.calls_monthly 2026-11-01' => 3, 'api.calls_monthly 2026-12-01' => 1])
        ->and(($this->plan)()->used(Limit::ApiCallsMonthly))->toBe(1)
        ->and(($this->plan)()->summary()['period'])->toBe(['from' => '2026-12-01', 'to' => '2027-01-01']);
});

it('goes on counting on a counter that was started before months followed the workspace', function () {
    ($this->in)('Asia/Kuala_Lumpur');

    // Written when months were cut in the application's timezone: same key, the first day of the month.
    DB::table('usage_counters')->insert([
        ['team_id' => $this->team->id, 'metric' => 'api.calls_monthly', 'period_start' => '2026-11-01', 'used' => 40, 'updated_at' => now()],
        ['team_id' => $this->team->id, 'metric' => 'posts.monthly', 'period_start' => '2026-11-01', 'used' => 7, 'updated_at' => now()],
    ]);

    ($this->plan)()->reserve(Limit::ApiCallsMonthly);
    ($this->plan)()->reserve(Limit::PostsMonthly, 2);
    ($this->plan)()->release(Limit::PostsMonthly, 1);

    expect(($this->rows)())->toBe(['api.calls_monthly 2026-11-01' => 41, 'posts.monthly 2026-11-01' => 8])
        ->and(($this->plan)()->used(Limit::ApiCallsMonthly))->toBe(41)
        ->and(($this->plan)()->remaining(Limit::ApiCallsMonthly))->toBe(59);
});

it('counts a post in the workspace month and gives it back to the same one', function (string $timezone, string $at, string $month) {
    $team = ($this->in)($timezone);
    $this->fakePlatform();
    $this->fakeMedia();
    $channel = $this->fakeChannel($team);

    $post = $this->draft($this->user, $team, [$channel]);
    app(SchedulePost::class)->handle($this->user, $post, $at);

    expect($this->target($post)->usage_period->toDateString())->toBe($month)
        ->and(($this->rows)())->toBe(["posts.monthly {$month}" => 1])
        // PostQuota and the meter agree on the month, whatever the timezone.
        ->and(app(PostQuota::class)->period($team, CarbonImmutable::parse($at))->toDateString())->toBe($month)
        ->and($this->meter->periodStart(CarbonImmutable::parse($at), $team))->toBe($month);

    app(UnschedulePost::class)->handle($this->user, $post->fresh());

    expect(($this->rows)())->toBe(["posts.monthly {$month}" => 0])
        ->and($this->target($post)->usage_period)->toBeNull();
})->with([
    'east of UTC: December there already' => ['Asia/Kuala_Lumpur', '2026-11-30T23:30:00Z', '2026-12-01'],
    'west of UTC: November there still' => ['America/New_York', '2026-12-01T02:00:00Z', '2026-11-01'],
    'UTC' => ['UTC', '2026-12-01T00:00:00Z', '2026-12-01'],
]);

it('reads the right month for a batch in a workspace west of UTC', function () {
    $team = ($this->in)('America/New_York');

    DB::table('usage_counters')->insert([
        ['team_id' => $team->id, 'metric' => 'posts.monthly', 'period_start' => '2026-11-01', 'used' => 45, 'updated_at' => now()],
        ['team_id' => $team->id, 'metric' => 'posts.monthly', 'period_start' => '2026-12-01', 'used' => 10, 'updated_at' => now()],
    ]);

    // December has room for 40 more; November only for 5.
    app(BatchQuota::class)->ensure($team, ['2026-12-01' => 40]);

    expect(fn () => app(BatchQuota::class)->ensure($team, ['2026-11-01' => 6]))->toThrow(BatchOverPlanLimit::class);
});

it('uses the application timezone only when no workspace is given', function () {
    expect($this->meter->periodStart(CarbonImmutable::parse('2026-11-30 23:59:59', 'UTC')))->toBe('2026-11-01')
        ->and($this->meter->zone())->toBe(config('app.timezone'))
        ->and($this->meter->zone(($this->in)('Asia/Kuala_Lumpur')))->toBe('Asia/Kuala_Lumpur')
        // A timezone that is not a real one falls back to UTC, as scheduling does.
        ->and($this->meter->zone(($this->in)('Mars/Olympus')))->toBe('UTC');
});
