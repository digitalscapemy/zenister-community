<?php

namespace Tests\Feature\Entitlements;

use App\Actions\Billing\AssignPlan;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use App\Exceptions\FeatureNotInPlan;
use App\Exceptions\PlanLimitReached;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

class EntitlementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_team_on_the_default_plan_gets_the_default_plan_values()
    {
        $entitlements = $this->entitlements(Team::factory()->create());

        $this->assertSame('free', $entitlements->plan()?->key);
        $this->assertSame(3, $entitlements->limit(Limit::Channels));
        // Free has the Inbox, not Insights.
        $this->assertTrue($entitlements->allows(Feature::Inbox));
        $this->assertFalse($entitlements->allows(Feature::Insights));
        $this->assertTrue($entitlements->allowsConnector('instagram'));
    }

    public function test_the_subscribed_plan_wins_over_the_default_plan()
    {
        $team = $this->teamOn([
            Limit::Channels->value => 10,
            Feature::Inbox->value => true,
            TeamEntitlements::CONNECTORS => ['instagram', 'facebook'],
        ]);

        $entitlements = $this->entitlements($team);

        $this->assertSame(10, $entitlements->limit(Limit::Channels));
        $this->assertTrue($entitlements->allows(Feature::Inbox));
        $this->assertTrue($entitlements->allowsConnector('instagram'));
        $this->assertFalse($entitlements->allowsConnector('x'));
    }

    public function test_a_team_override_wins_over_the_plan()
    {
        $team = $this->teamOn([Limit::Channels->value => 10, Feature::Mcp->value => false]);

        $team->forceFill(['limit_overrides' => [
            Limit::Channels->value => ['value' => 25],
            Feature::Mcp->value => ['value' => true, 'expires_at' => now()->addMonth()->toIso8601String()],
        ]])->save();

        $entitlements = $this->entitlements($team);

        $this->assertSame(25, $entitlements->limit(Limit::Channels));
        $this->assertTrue($entitlements->allows(Feature::Mcp));
    }

    public function test_an_expired_override_is_ignored()
    {
        $team = $this->teamOn([Limit::Channels->value => 10]);

        $team->forceFill(['limit_overrides' => [
            Limit::Channels->value => ['value' => 25, 'expires_at' => now()->subDay()->toIso8601String()],
        ]])->save();

        $this->assertSame(10, $this->entitlements($team)->limit(Limit::Channels));
    }

    public function test_a_key_missing_from_the_plan_falls_back_to_the_default_plan()
    {
        $plan = Plan::factory()->create(['entitlements' => [Limit::Channels->value => 10]]);
        $team = Team::factory()->create();
        app(AssignPlan::class)->handle($team, $plan);

        $entitlements = $this->entitlements($team);

        $this->assertSame(10, $entitlements->limit(Limit::Channels));
        $this->assertSame(1, $entitlements->limit(Limit::Members));
    }

    public function test_a_team_without_a_live_subscription_falls_back_to_the_default_plan()
    {
        $team = $this->teamOn([Limit::Channels->value => 10]);

        $team->subscriptions()->live()->get()->each->update(['status' => 'canceled']);

        $entitlements = $this->entitlements($team);

        $this->assertNull($entitlements->subscription());
        $this->assertSame('free', $entitlements->plan()?->key);
        $this->assertSame(3, $entitlements->limit(Limit::Channels));
    }

    public function test_everything_is_denied_when_no_plan_defines_a_key()
    {
        Subscription::query()->delete();
        Plan::query()->delete();

        $entitlements = $this->entitlements(Team::factory()->create());

        $this->assertNull($entitlements->plan());
        $this->assertSame(0, $entitlements->limit(Limit::Channels));
        $this->assertFalse($entitlements->allows(Feature::Inbox));
        $this->assertFalse($entitlements->allowsConnector('instagram'));
    }

    public function test_a_null_limit_is_unlimited()
    {
        $team = $this->teamOn([Limit::Members->value => null]);
        $team->members()->attach(User::factory()->count(5)->create(), ['role' => 'editor']);

        $entitlements = $this->entitlements($team);

        $this->assertNull($entitlements->limit(Limit::Members));
        $this->assertNull($entitlements->remaining(Limit::Members));
        $this->assertSame(5, $entitlements->used(Limit::Members));

        $entitlements->ensure(Limit::Members, 1000);
    }

    public function test_an_override_can_lift_a_limit_to_unlimited()
    {
        $team = $this->teamOn([Limit::PostsMonthly->value => 30]);

        $team->forceFill(['limit_overrides' => [Limit::PostsMonthly->value => ['value' => null]]])->save();

        $this->assertNull($this->entitlements($team)->limit(Limit::PostsMonthly));
    }

    public function test_a_capped_limit_reports_usage_and_what_is_left()
    {
        $team = $this->teamOn([Limit::Members->value => 3]);
        $team->members()->attach(User::factory()->count(2)->create(), ['role' => 'editor']);

        $entitlements = $this->entitlements($team);

        $this->assertSame(3, $entitlements->limit(Limit::Members));
        $this->assertSame(2, $entitlements->used(Limit::Members));
        $this->assertSame(1, $entitlements->remaining(Limit::Members));
    }

    public function test_storage_is_stored_in_gigabytes_and_answered_in_bytes()
    {
        $team = $this->teamOn([Limit::MediaStorage->value => 2]);

        $this->assertSame(2 * 1024 ** 3, $this->entitlements($team)->limit(Limit::MediaStorage));
    }

    public function test_ensure_passes_up_to_the_limit_and_throws_beyond_it()
    {
        $team = $this->teamOn([Limit::Members->value => 3]);
        $team->members()->attach(User::factory()->count(2)->create(), ['role' => 'editor']);

        $entitlements = $this->entitlements($team);

        $entitlements->ensure(Limit::Members);

        try {
            $entitlements->ensure(Limit::Members, 2);
            $this->fail('Expected the limit to be reached.');
        } catch (PlanLimitReached $e) {
            $this->assertSame(Limit::Members, $e->limit);
            $this->assertSame(2, $e->used);
            $this->assertSame(3, $e->allowed);
        }
    }

    public function test_ensure_throws_when_the_limit_is_already_full()
    {
        $team = $this->teamOn([Limit::Members->value => 1]);
        $team->members()->attach(User::factory()->create(), ['role' => 'editor']);

        $this->expectException(PlanLimitReached::class);

        $this->entitlements($team)->ensure(Limit::Members);
    }

    public function test_ensure_feature_throws_when_the_plan_lacks_it()
    {
        $entitlements = $this->entitlements($this->teamOn([Feature::Inbox->value => true, Feature::Api->value => false]));

        $entitlements->ensureFeature(Feature::Inbox);

        $this->expectException(FeatureNotInPlan::class);

        $entitlements->ensureFeature(Feature::Api);
    }

    public function test_answers_are_cached_for_the_request()
    {
        $team = $this->teamOn([Limit::Members->value => 3]);
        $entitlements = app(Entitlements::class)->for($team);

        $entitlements->limit(Limit::Members);
        $entitlements->used(Limit::Members);

        DB::enableQueryLog();

        $entitlements->limit(Limit::Members);
        $entitlements->allows(Feature::Inbox);
        $entitlements->used(Limit::Members);
        $entitlements->remaining(Limit::Members);
        app(Entitlements::class)->for($team)->plan();

        $this->assertCount(0, DB::getQueryLog());
    }

    public function test_the_cache_is_dropped_when_the_teams_plan_changes()
    {
        $team = Team::factory()->create();

        $this->assertSame(3, app(Entitlements::class)->for($team)->limit(Limit::Channels));

        app(AssignPlan::class)->handle($team, Plan::factory()->withEntitlements([Limit::Channels->value => 10])->create());

        $this->assertSame(10, app(Entitlements::class)->for($team)->limit(Limit::Channels));
    }

    public function test_only_metered_limits_can_be_reserved()
    {
        $this->expectException(LogicException::class);

        $this->entitlements(Team::factory()->create())->reserve(Limit::Channels);
    }

    public function test_a_limit_reached_renders_as_a_json_problem_naming_the_limit()
    {
        Route::post('_test/entitlements/limit', fn () => throw new PlanLimitReached(Limit::PostsMonthly, 30, 30));

        $this->postJson('_test/entitlements/limit')
            ->assertStatus(402)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJson([
                'status' => 402,
                'code' => 'plan_limit_reached',
                'limit' => 'posts_per_month',
                'used' => 30,
                'allowed' => 30,
                'upgrade_url' => null,
            ]);
    }

    public function test_a_missing_feature_renders_as_a_json_problem_naming_the_feature()
    {
        Route::get('_test/entitlements/feature', fn () => throw new FeatureNotInPlan(Feature::Inbox));

        $this->getJson('_test/entitlements/feature')
            ->assertStatus(402)
            ->assertJson(['code' => 'feature_not_in_plan', 'feature' => 'inbox']);
    }

    public function test_a_limit_reached_sends_an_inertia_form_back_with_the_error()
    {
        Route::post('_test/entitlements/limit', fn () => throw new PlanLimitReached(Limit::Channels, 3, 3))
            ->middleware('web');

        $this->from('/somewhere')
            ->post('_test/entitlements/limit', [], ['X-Inertia' => 'true'])
            ->assertRedirect('/somewhere')
            ->assertSessionHasErrors(['entitlement' => "Your plan's limit for channels has been reached."]);
    }

    public function test_the_entitlements_summary_is_shared_with_inertia_only_on_request()
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('plan'))
            ->assertInertia(fn (Assert $page) => $page
                ->missing('entitlements')
                ->reloadOnly('entitlements', fn (Assert $reload) => $reload
                    ->where('entitlements.plan.key', 'free')
                    ->where('entitlements.plan.status', 'active')
                    ->where('entitlements.limits.members', ['used' => 1, 'allowed' => 1, 'remaining' => 0])
                    ->where('entitlements.limits.posts_per_month.allowed', null)
                    ->where('entitlements.features.inbox', true)
                    ->where('entitlements.features.insights', false)
                    ->has('entitlements.period.from')
                ),
            );
    }

    /**
     * A team on a plan with the given entitlements on top of the factory defaults.
     *
     * @param  array<string, mixed>  $entitlements
     */
    private function teamOn(array $entitlements): Team
    {
        $team = Team::factory()->create();

        app(AssignPlan::class)->handle($team, Plan::factory()->withEntitlements($entitlements)->create());

        return $team;
    }

    private function entitlements(Team $team): TeamEntitlements
    {
        return app(Entitlements::class)->for($team);
    }
}
