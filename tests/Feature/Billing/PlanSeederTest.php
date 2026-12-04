<?php

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use App\Models\Plan;
use App\Models\PlanPrice;
use Database\Seeders\PlanSeeder;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Billing\BillingWorld;

/*
| The placeholder plans: Free from the migration, Creator and Professional from
| `db:seed --class=PlanSeeder`. Whatever an admin changed is left alone.
*/

it('leaves a fresh database with the free plan only', function () {
    expect(Plan::query()->pluck('key')->all())->toBe(['free']);
});

it('switches MCP on for an existing free plan and keeps a quota an admin set', function () {
    $migration = require database_path('migrations/2026_11_25_990001_give_free_plan_mcp.php');
    $free = Plan::query()->where('key', 'free')->firstOrFail();

    $free->forceFill(['entitlements' => [...$free->entitlements, Feature::Mcp->value => false, Limit::ApiCallsMonthly->value => 0]])->save();
    $migration->up();

    expect($free->fresh()->entitlements[Feature::Mcp->value])->toBeTrue()
        ->and($free->fresh()->entitlements[Limit::ApiCallsMonthly->value])->toBeNull()
        ->and($free->fresh()->entitlements[Feature::Api->value])->toBeFalse();

    $free->forceFill(['entitlements' => [...$free->fresh()->entitlements, Feature::Mcp->value => false, Limit::ApiCallsMonthly->value => 50]])->save();
    $migration->up();

    expect($free->fresh()->entitlements[Feature::Mcp->value])->toBeTrue()
        ->and($free->fresh()->entitlements[Limit::ApiCallsMonthly->value])->toBe(50);
});

it('drops the old seeded monthly post and API call quotas and keeps one an admin chose', function () {
    $migration = require database_path('migrations/2026_11_25_990002_remove_monthly_post_and_api_quotas.php');
    // The plans of that time: Pro and Team (renamed Creator and Professional on 2026-11-27).
    foreach (['pro', 'team'] as $key) {
        Plan::factory()->create(['key' => $key, 'is_default' => false, 'entitlements' => PlanSeeder::PAID_PLANS['creator']['entitlements']]);
    }
    $plans = Plan::query()->get()->keyBy('key');
    $set = fn (string $key, Limit $limit, ?int $value) => $plans[$key]->forceFill(['entitlements' => [...$plans[$key]->fresh()->entitlements, $limit->value => $value]])->save();

    $set('free', Limit::ApiCallsMonthly, 1000);
    $set('pro', Limit::ApiCallsMonthly, 10000);
    $set('team', Limit::ApiCallsMonthly, 250000);
    $set('free', Limit::PostsMonthly, 30);
    $set('team', Limit::PostsMonthly, 7000);
    $migration->up();

    expect($plans['free']->fresh()->entitlements[Limit::ApiCallsMonthly->value])->toBeNull()
        ->and($plans['pro']->fresh()->entitlements[Limit::ApiCallsMonthly->value])->toBeNull()
        ->and($plans['team']->fresh()->entitlements[Limit::ApiCallsMonthly->value])->toBe(250000)
        ->and($plans['free']->fresh()->entitlements[Limit::PostsMonthly->value])->toBeNull()
        ->and($plans['team']->fresh()->entitlements[Limit::PostsMonthly->value])->toBe(7000);
});

it('adds Creator and Professional with monthly and yearly prices in MYR and USD', function () {
    $this->seed(PlanSeeder::class);

    expect(Plan::query()->orderBy('tier')->pluck('key')->all())->toBe(['free', 'creator', 'professional'])
        ->and(Plan::default()?->key)->toBe('free');

    foreach (PlanSeeder::PAID_PLANS as $key => $definition) {
        $plan = Plan::query()->where('key', $key)->firstOrFail();

        expect($plan->name)->toBe($definition['name'])
            ->and($plan->is_public)->toBeTrue()
            ->and($plan->is_default)->toBeFalse()
            ->and($plan->trial_days)->toBe(14)
            ->and($plan->entitlements)->toBe($definition['entitlements'])
            ->and($plan->prices()->count())->toBe(4);

        foreach ($definition['prices'] as $currency => $amounts) {
            foreach ($amounts as $interval => $amount) {
                expect($plan->prices()->where(['currency' => $currency, 'interval' => $interval, 'status' => 'active'])->value('amount_minor'))->toBe($amount);
            }
        }
    }
});

it('gives every plan a value for every limit and feature', function () {
    $plans = ['free' => PlanSeeder::FREE_PLAN_ENTITLEMENTS, ...array_map(fn (array $plan): array => $plan['entitlements'], PlanSeeder::PAID_PLANS)];

    $keys = [...array_column(Limit::cases(), 'value'), ...array_column(Feature::cases(), 'value'), TeamEntitlements::CONNECTORS];

    foreach ($plans as $entitlements) {
        expect(array_keys($entitlements))->toEqualCanonicalizing($keys);
    }

    // Free has the Inbox and MCP, not Insights or the API; the paid plans switch everything on.
    foreach (Feature::cases() as $feature) {
        expect(PlanSeeder::FREE_PLAN_ENTITLEMENTS[$feature->value])->toBe(in_array($feature, [Feature::Mcp, Feature::Inbox], true))
            ->and(PlanSeeder::PAID_PLANS['creator']['entitlements'][$feature->value])->toBeTrue()
            ->and(PlanSeeder::PAID_PLANS['professional']['entitlements'][$feature->value])->toBeTrue();
    }

    // No monthly quota on API and MCP calls, and unlimited posts, on any plan.
    $unlimited = [Limit::ApiCallsMonthly, Limit::PostsMonthly];

    foreach ($plans as $entitlements) {
        foreach ($unlimited as $limit) {
            expect($entitlements[$limit->value])->toBeNull();
        }
    }

    // Each step up allows at least as much as the one below (Creator is for one person, like Free).
    foreach (array_filter(Limit::cases(), fn (Limit $limit): bool => ! in_array($limit, $unlimited, true)) as $limit) {
        expect(PlanSeeder::PAID_PLANS['creator']['entitlements'][$limit->value])->toBeGreaterThanOrEqual(PlanSeeder::FREE_PLAN_ENTITLEMENTS[$limit->value])
            ->and(PlanSeeder::PAID_PLANS['professional']['entitlements'][$limit->value])->toBeGreaterThan(PlanSeeder::PAID_PLANS['creator']['entitlements'][$limit->value]);
    }
});

it('prices a year below twelve months', function () {
    foreach (PlanSeeder::PAID_PLANS as $definition) {
        foreach ($definition['prices'] as $amounts) {
            expect($amounts['year'])->toBeLessThan($amounts['month'] * 12)->toBeGreaterThan($amounts['month']);
        }
    }
});

it('can be run again without adding anything', function () {
    $this->seed(PlanSeeder::class);
    $this->seed(PlanSeeder::class);

    expect(Plan::query()->count())->toBe(3)
        ->and(PlanPrice::query()->count())->toBe(8);
});

it('never overwrites a plan or a price an admin changed', function () {
    $this->seed(PlanSeeder::class);

    $pro = Plan::query()->where('key', 'creator')->firstOrFail();
    $pro->update(['name' => 'Growth', 'trial_days' => 7, 'entitlements' => [...$pro->entitlements, Limit::Channels->value => 12]]);

    // The admin replaced the monthly MYR price and stopped selling yearly in USD.
    $pro->prices()->where(['currency' => 'MYR', 'interval' => 'month'])->update(['status' => 'archived']);
    $pro->prices()->create(['currency' => 'MYR', 'interval' => 'month', 'amount_minor' => 5900, 'status' => 'active']);
    $pro->prices()->where(['currency' => 'USD', 'interval' => 'year'])->update(['status' => 'archived']);

    $this->seed(PlanSeeder::class);

    $pro->refresh();

    expect($pro->name)->toBe('Growth')
        ->and($pro->trial_days)->toBe(7)
        ->and($pro->entitlements[Limit::Channels->value])->toBe(12)
        ->and($pro->prices()->where(['currency' => 'MYR', 'interval' => 'month', 'status' => 'active'])->pluck('amount_minor')->all())->toBe([5900])
        ->and($pro->prices()->where(['currency' => 'USD', 'interval' => 'year', 'status' => 'active'])->exists())->toBeFalse()
        ->and($pro->prices()->count())->toBe(5);
});

it('does not bring back prices of a plan that exists without them', function () {
    Plan::factory()->create(['key' => 'professional', 'name' => 'Agency']);

    $this->seed(PlanSeeder::class);

    $team = Plan::query()->where('key', 'professional')->firstOrFail();

    expect($team->name)->toBe('Agency')
        ->and($team->prices()->count())->toBe(0)
        ->and(Plan::query()->where('key', 'creator')->firstOrFail()->prices()->count())->toBe(4);
});

it('fills the plan picker and the entitlements of a workspace that moves up', function () {
    $this->withoutVite();
    BillingWorld::boot();

    $this->seed(PlanSeeder::class);

    [$owner, $team] = BillingWorld::owner();

    $this->actingAs($owner)->get("/settings/workspaces/{$team->slug}/billing")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('plans', 3)
            ->where('plans.0.key', 'free')
            ->where('plans.0.features', ['inbox' => true, 'insights' => false, 'api' => false, 'mcp' => true])
            ->where('plans.0.prices', [])
            ->where('plans.1.key', 'creator')
            ->where('plans.1.trial_days', 14)
            ->where('plans.1.limits.channels', 8)
            ->where('plans.1.limits.media_storage_bytes', 10 * 1024 ** 3)
            ->where('plans.1.features', ['inbox' => true, 'insights' => true, 'api' => true, 'mcp' => true])
            ->has('plans.1.prices', 4)
            ->where('plans.2.key', 'professional')
            ->where('plans.2.limits.members', 5)
            ->has('plans.2.prices', 4)
            ->where('currencies', ['MYR', 'USD']));

    // Start the Creator trial: the workspace gets what Creator allows.
    $price = Plan::query()->where('key', 'creator')->firstOrFail()->prices()->where(['currency' => 'MYR', 'interval' => 'month'])->firstOrFail();

    $this->actingAs($owner)
        ->post("/settings/workspaces/{$team->slug}/billing/subscribe", ['price_id' => $price->id, 'trial' => true])
        ->assertRedirect();

    $entitlements = tap(app(Entitlements::class), fn (Entitlements $all) => $all->flush())->for($team->fresh());

    expect($entitlements->plan()?->key)->toBe('creator')
        ->and($entitlements->limit(Limit::Channels))->toBe(8)
        ->and($entitlements->limit(Limit::PostsMonthly))->toBeNull()
        ->and($entitlements->allows(Feature::Inbox))->toBeTrue()
        ->and($entitlements->allows(Feature::Mcp))->toBeTrue();
});

it('turns an existing Pro and Team into Creator and Professional, archiving the old prices', function () {
    $migration = require database_path('migrations/2026_11_30_300050_creator_and_professional_plans.php');
    $pro = Plan::factory()->create(['key' => 'pro', 'name' => 'Pro', 'is_default' => false, 'tier' => 1]);
    $old = $pro->prices()->create(['currency' => 'USD', 'interval' => 'month', 'amount_minor' => 1200, 'status' => 'active']);
    Plan::factory()->create(['key' => 'team', 'name' => 'Team', 'is_default' => false, 'tier' => 2]);

    $migration->up();

    $creator = Plan::query()->where('key', 'creator')->firstOrFail();
    $free = Plan::query()->where('key', 'free')->firstOrFail();

    expect($creator->id)->toBe($pro->id)
        ->and($creator->name)->toBe('Creator')
        ->and($creator->entitlements)->toBe(PlanSeeder::PAID_PLANS['creator']['entitlements'])
        ->and($old->fresh()->status)->toBe('archived')
        ->and($creator->prices()->where(['currency' => 'USD', 'interval' => 'month', 'status' => 'active'])->value('amount_minor'))->toBe(900)
        ->and($creator->prices()->where('status', 'active')->count())->toBe(4)
        ->and(Plan::query()->where('key', 'professional')->firstOrFail()->name)->toBe('Professional')
        ->and($free->entitlements[Feature::Inbox->value])->toBeTrue()
        ->and($free->entitlements[Feature::Insights->value])->toBeFalse()
        ->and($free->entitlements[Limit::Workspaces->value])->toBe(1);

    // Running it again changes nothing.
    $migration->up();
    expect($creator->prices()->count())->toBe(5);
});
