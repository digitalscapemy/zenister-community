<?php

namespace App\Actions\Billing;

use App\Entitlements\Entitlements;
use App\Entitlements\PlanEnforcement;
use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Team;
use Illuminate\Support\Facades\DB;

/**
 * Put a team on a plan without going through a payment provider: the
 * default plan for new teams and for teams whose paid plan ended, and plan
 * changes made by an admin.
 *
 * The team is brought in line with the plan in the same transaction
 * (App\Entitlements\PlanEnforcement): what it has more of than the plan
 * allows is paused or held, and what was waiting for room is let go.
 */
class AssignPlan
{
    /**
     * Move the team to the given plan, ending its current subscription.
     *
     * @param  bool  $enforce  False only for a team that was just created: it has nothing yet.
     */
    public function handle(Team $team, Plan $plan, bool $enforce = true): Subscription
    {
        return DB::transaction(function () use ($team, $plan, $enforce) {
            $team->subscriptions()->live()->get()->each->update([
                'status' => SubscriptionStatus::Canceled,
                'canceled_at' => now(),
                'ended_at' => now(),
            ]);

            $subscription = $team->subscriptions()->create([
                'plan_id' => $plan->id,
                'gateway' => 'manual',
                'status' => SubscriptionStatus::Active,
                'current_period_start' => now(),
            ]);

            if ($enforce) {
                app(Entitlements::class)->forget($team);
                app(PlanEnforcement::class)->apply($team);
            }

            return $subscription;
        });
    }

    /**
     * Put the team on the default plan, unless it already has a live
     * subscription or no default plan exists.
     */
    public function toDefault(Team $team): ?Subscription
    {
        if ($team->subscriptions()->live()->exists()) {
            return null;
        }

        $plan = Plan::default();

        return $plan ? $this->handle($team, $plan, enforce: ! $team->wasRecentlyCreated) : null;
    }

    /**
     * Put every team without a live subscription on the default plan.
     * Returns how many teams were assigned.
     */
    public function backfill(): int
    {
        $assigned = 0;

        Team::withTrashed()
            ->whereDoesntHave('subscriptions', fn ($query) => $query->live())
            ->eachById(function (Team $team) use (&$assigned) {
                if ($this->toDefault($team)) {
                    $assigned++;
                }
            });

        return $assigned;
    }
}
