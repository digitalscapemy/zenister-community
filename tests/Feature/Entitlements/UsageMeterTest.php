<?php

namespace Tests\Feature\Entitlements;

use App\Actions\Billing\AssignPlan;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use App\Entitlements\UsageMeter;
use App\Exceptions\PlanLimitReached;
use App\Models\Plan;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class UsageMeterTest extends TestCase
{
    use RefreshDatabase;

    public function test_reserving_counts_one_per_target_channel()
    {
        $entitlements = $this->entitlements(postsPerMonth: 30);

        // One post going to three channels.
        $entitlements->reserve(Limit::PostsMonthly, 3);
        $entitlements->reserve(Limit::PostsMonthly);

        $this->assertSame(4, $entitlements->used(Limit::PostsMonthly));
        $this->assertSame(26, $entitlements->remaining(Limit::PostsMonthly));
    }

    public function test_reserving_stops_exactly_at_the_limit()
    {
        $entitlements = $this->entitlements(postsPerMonth: 5);

        $entitlements->reserve(Limit::PostsMonthly, 5);

        try {
            $entitlements->reserve(Limit::PostsMonthly);
            $this->fail('Expected the limit to be reached.');
        } catch (PlanLimitReached $e) {
            $this->assertSame(Limit::PostsMonthly, $e->limit);
            $this->assertSame(5, $e->used);
            $this->assertSame(5, $e->allowed);
        }

        $this->assertSame(5, $entitlements->used(Limit::PostsMonthly));
    }

    public function test_a_reservation_that_does_not_fit_consumes_nothing()
    {
        $entitlements = $this->entitlements(postsPerMonth: 5);

        $entitlements->reserve(Limit::PostsMonthly, 4);

        try {
            $entitlements->reserve(Limit::PostsMonthly, 2);
            $this->fail('Expected the limit to be reached.');
        } catch (PlanLimitReached) {
            //
        }

        $this->assertSame(4, $entitlements->used(Limit::PostsMonthly));

        $entitlements->reserve(Limit::PostsMonthly);

        $this->assertSame(0, $entitlements->remaining(Limit::PostsMonthly));
    }

    public function test_an_unlimited_plan_keeps_counting_without_a_ceiling()
    {
        $entitlements = $this->entitlements(postsPerMonth: null);

        $entitlements->reserve(Limit::PostsMonthly, 10000);

        $this->assertSame(10000, $entitlements->used(Limit::PostsMonthly));
        $this->assertNull($entitlements->remaining(Limit::PostsMonthly));
    }

    public function test_releasing_gives_usage_back_and_never_goes_below_zero()
    {
        $entitlements = $this->entitlements(postsPerMonth: 30);

        $entitlements->reserve(Limit::PostsMonthly, 3);
        $entitlements->release(Limit::PostsMonthly, 2);

        $this->assertSame(1, $entitlements->used(Limit::PostsMonthly));

        $entitlements->release(Limit::PostsMonthly, 5);

        $this->assertSame(0, $entitlements->used(Limit::PostsMonthly));
    }

    public function test_usage_starts_again_in_a_new_calendar_month()
    {
        $this->travelTo(Carbon::parse('2026-11-30 23:00:00', config('app.timezone')));

        $team = $this->team(postsPerMonth: 5);
        $entitlements = app(Entitlements::class)->for($team);

        $entitlements->reserve(Limit::PostsMonthly, 5);

        $this->assertSame(0, $entitlements->remaining(Limit::PostsMonthly));

        $this->travelTo(Carbon::parse('2026-12-01 00:05:00', config('app.timezone')));
        app(Entitlements::class)->flush();

        $entitlements = app(Entitlements::class)->for($team);

        $this->assertSame(0, $entitlements->used(Limit::PostsMonthly));
        $this->assertSame(5, $entitlements->remaining(Limit::PostsMonthly));

        $entitlements->reserve(Limit::PostsMonthly, 2);

        $this->assertSame(2, $entitlements->used(Limit::PostsMonthly));
        $this->assertSame(5, $entitlements->used(Limit::PostsMonthly, Carbon::parse('2026-11-15')));

        $this->assertDatabaseHas('usage_counters', [
            'team_id' => $team->id,
            'metric' => 'posts.monthly',
            'period_start' => '2026-11-01',
            'used' => 5,
        ]);
        $this->assertDatabaseHas('usage_counters', [
            'team_id' => $team->id,
            'metric' => 'posts.monthly',
            'period_start' => '2026-12-01',
            'used' => 2,
        ]);
    }

    public function test_a_post_scheduled_for_next_month_counts_against_that_month()
    {
        $this->travelTo(Carbon::parse('2026-11-25 12:00:00', config('app.timezone')));

        $entitlements = $this->entitlements(postsPerMonth: 5);
        $nextMonth = Carbon::parse('2026-12-10 09:00:00', config('app.timezone'));

        $entitlements->reserve(Limit::PostsMonthly, 5, $nextMonth);

        $this->assertSame(0, $entitlements->used(Limit::PostsMonthly));
        $this->assertSame(5, $entitlements->used(Limit::PostsMonthly, $nextMonth));
        $this->assertSame(0, $entitlements->remaining(Limit::PostsMonthly, $nextMonth));

        $entitlements->ensure(Limit::PostsMonthly);

        $this->expectException(PlanLimitReached::class);

        $entitlements->ensure(Limit::PostsMonthly, 1, $nextMonth);
    }

    public function test_counters_are_kept_per_team_and_per_metric()
    {
        $first = $this->entitlements(postsPerMonth: 30);
        $second = $this->entitlements(postsPerMonth: 30);

        $first->reserve(Limit::PostsMonthly, 7);
        $first->reserve(Limit::ApiCallsMonthly, 2);

        $this->assertSame(7, $first->used(Limit::PostsMonthly));
        $this->assertSame(2, $first->used(Limit::ApiCallsMonthly));
        $this->assertSame(0, $second->used(Limit::PostsMonthly));
    }

    public function test_the_period_is_the_first_day_of_the_calendar_month()
    {
        $meter = new UsageMeter;

        $this->assertSame('2026-02-01', $meter->periodStart(Carbon::parse('2026-02-28 23:59:59', config('app.timezone'))));
        $this->assertSame('2026-03-01', $meter->periodEnd(Carbon::parse('2026-02-28 23:59:59', config('app.timezone')))->toDateString());
    }

    private function team(?int $postsPerMonth): Team
    {
        $team = Team::factory()->create();

        app(AssignPlan::class)->handle($team, Plan::factory()->withEntitlements([
            Limit::PostsMonthly->value => $postsPerMonth,
        ])->create());

        return $team;
    }

    private function entitlements(?int $postsPerMonth): TeamEntitlements
    {
        return app(Entitlements::class)->for($this->team($postsPerMonth));
    }
}
