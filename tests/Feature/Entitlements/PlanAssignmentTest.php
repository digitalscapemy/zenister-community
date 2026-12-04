<?php

namespace Tests\Feature\Entitlements;

use App\Actions\Billing\AssignPlan;
use App\Actions\Teams\CreateTeam;
use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_free_plan_is_seeded_as_the_default_plan()
    {
        $plan = Plan::default();

        $this->assertNotNull($plan);
        $this->assertSame('free', $plan->key);
        $this->assertSame(PlanSeeder::FREE_PLAN_ENTITLEMENTS, $plan->entitlements);
        $this->assertSame(1, Plan::count());
    }

    public function test_a_team_created_through_the_action_is_put_on_the_default_plan()
    {
        $user = User::factory()->create();

        $team = app(CreateTeam::class)->handle($user, 'Kopi Tanjung');

        $subscription = $team->subscription;

        $this->assertNotNull($subscription);
        $this->assertTrue($subscription->plan->is(Plan::default()));
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertSame('manual', $subscription->gateway);
    }

    public function test_the_personal_team_of_a_new_user_is_put_on_the_default_plan()
    {
        $user = User::factory()->create();

        $this->assertSame('free', $user->currentTeam->subscription?->plan->key);
    }

    public function test_a_team_gets_no_subscription_when_there_is_no_default_plan()
    {
        Subscription::query()->delete();
        Plan::query()->delete();

        $team = Team::factory()->create();

        $this->assertNull($team->subscription);
    }

    public function test_seeding_backfills_teams_without_a_plan_and_is_safe_to_repeat()
    {
        $withoutPlan = Team::withoutEvents(fn () => Team::factory()->create());
        $withPlan = Team::factory()->create();

        $this->assertNull($withoutPlan->subscription);

        $this->seed(PlanSeeder::class);
        $this->seed(PlanSeeder::class);

        $this->assertSame('free', $withoutPlan->fresh()->subscription?->plan->key);
        $this->assertSame(1, $withoutPlan->subscriptions()->count());
        $this->assertSame(1, $withPlan->subscriptions()->count());
        // Free, plus the paid placeholder plans the seeder adds.
        $this->assertSame(['free', 'creator', 'professional'], Plan::query()->orderBy('tier')->pluck('key')->all());
    }

    public function test_seeding_does_not_overwrite_a_plan_that_was_edited()
    {
        Plan::default()->update(['name' => 'Starter']);

        $this->seed(PlanSeeder::class);

        $this->assertSame('Starter', Plan::default()->name);
    }

    public function test_assigning_a_plan_ends_the_previous_subscription()
    {
        $team = Team::factory()->create();
        $pro = Plan::factory()->create(['key' => 'pro']);

        app(AssignPlan::class)->handle($team, $pro);

        $this->assertSame('pro', $team->fresh()->subscription?->plan->key);
        $this->assertSame(2, $team->subscriptions()->count());
        $this->assertSame(1, $team->subscriptions()->live()->count());
    }
}
