<?php

namespace Database\Seeders;

use App\Actions\Billing\AssignPlan;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use App\Enums\PlanStatus;
use App\Models\Plan;
use Illuminate\Database\Seeder;

/**
 * Creates the plans and puts every team without a plan on the default one.
 *
 * Safe to run repeatedly: a plan that exists (by key) is left exactly as it
 * is, prices included, so values changed from the admin panel are never
 * overwritten.
 *
 *   php artisan db:seed --class=PlanSeeder
 *
 * The migration that creates the plan tables calls run() on a bare instance
 * and gets the default plan only, so a fresh database starts with one plan.
 * The paid plans are added when this class runs as a seeder (`db:seed`).
 */
class PlanSeeder extends Seeder
{
    /**
     * The Free plan (owner decisions 2026-11-25 and 2026-11-27).
     *
     * This constant
     * and PAID_PLANS below are the only places plan numbers are written
     * down; change them here (before launch) or in the database (after).
     *
     * null = unlimited.
     *
     * @var array<string, mixed>
     */
    public const FREE_PLAN_ENTITLEMENTS = [
        Limit::Channels->value => 3,
        Limit::Members->value => 1,
        // Unlimited posts on every plan (owner decision 2026-11-25); plans differ by channels, members and features.
        Limit::PostsMonthly->value => null,
        Limit::MediaStorage->value => 1, // GB
        Limit::ActiveFlows->value => 1,
        // No monthly quota on API and MCP calls on any plan. Abuse is held
        // by the per-minute rate limits in config/api.php
        // and config/mcp.php; what users can do is held by the other limits.
        // An admin can still set a number here as a fair-use cap.
        Limit::ApiCallsMonthly->value => null,
        Limit::InsightsHistoryDays->value => 30, // only matters once Insights is switched on
        // One workspace: more come with a paid plan (owner decision 2026-11-27).
        Limit::Workspaces->value => 1,
        // Owner decision 2026-11-27: Free has the Inbox, not Insights.
        Feature::Inbox->value => true,
        Feature::Insights->value => false,
        Feature::Api->value => false,
        // Owner decision 2026-11-25: every Free workspace gets MCP.
        Feature::Mcp->value => true,
        TeamEntitlements::CONNECTORS => '*',
    ];

    /**
     * The paid plans (owner decision 2026-11-27): Creator and Professional,
     * priced in USD first, with a MYR price so Malaysians can pay by FPX
     * through CHIP (CHIP takes MYR only). A year costs ten months. Prices
     * are in minor units (cents, sen) and exclude tax.
     *
     * null = unlimited.
     *
     * @var array<string, array{
     *     name: string,
     *     description: string,
     *     tier: int,
     *     trial_days: int,
     *     entitlements: array<string, mixed>,
     *     prices: array<string, array{month: int, year: int}>,
     * }>
     */
    public const PAID_PLANS = [
        'creator' => [
            'name' => 'Creator',
            'description' => 'For a creator or small business that runs its own channels.',
            'tier' => 1,
            'trial_days' => 14,
            'entitlements' => [
                Limit::Channels->value => 8,
                Limit::Members->value => 1,
                Limit::PostsMonthly->value => null,
                Limit::MediaStorage->value => 10, // GB
                Limit::ActiveFlows->value => 5,
                Limit::ApiCallsMonthly->value => null,
                Limit::InsightsHistoryDays->value => 90,
                Limit::Workspaces->value => 2,
                Feature::Inbox->value => true,
                Feature::Insights->value => true,
                Feature::Api->value => true,
                Feature::Mcp->value => true,
                TeamEntitlements::CONNECTORS => '*',
            ],
            'prices' => [
                'USD' => ['month' => 900, 'year' => 9000],
                'MYR' => ['month' => 3900, 'year' => 39000],
            ],
        ],
        'professional' => [
            'name' => 'Professional',
            'description' => 'For agencies and teams that run several brands together.',
            'tier' => 2,
            'trial_days' => 14,
            'entitlements' => [
                Limit::Channels->value => 25,
                Limit::Members->value => 5,
                Limit::PostsMonthly->value => null,
                Limit::MediaStorage->value => 50, // GB
                Limit::ActiveFlows->value => 25,
                Limit::ApiCallsMonthly->value => null,
                Limit::InsightsHistoryDays->value => 365,
                Limit::Workspaces->value => 5,
                Feature::Inbox->value => true,
                Feature::Insights->value => true,
                Feature::Api->value => true,
                Feature::Mcp->value => true,
                TeamEntitlements::CONNECTORS => '*',
            ],
            'prices' => [
                'USD' => ['month' => 2900, 'year' => 29000],
                'MYR' => ['month' => 12900, 'year' => 129000],
            ],
        ],
    ];

    /**
     * Seed the plans.
     */
    public function run(): void
    {
        $this->seedDefaultPlan();

        // Set by `db:seed` and by Seeder::call(), not by the migration.
        if (isset($this->container)) {
            $this->seedPaidPlans();
        }

        (new AssignPlan)->backfill();
    }

    /**
     * The free plan new workspaces are put on.
     */
    public function seedDefaultPlan(): Plan
    {
        return Plan::query()->firstOrCreate(['key' => 'free'], [
            'name' => 'Free',
            'description' => null,
            'tier' => 0,
            'status' => PlanStatus::Active,
            'is_public' => true,
            'is_default' => Plan::default() === null,
            'trial_days' => 0,
            'entitlements' => self::FREE_PLAN_ENTITLEMENTS,
            'sort' => 0,
        ]);
    }

    /**
     * The paid placeholder plans with their prices. A plan that already
     * exists is not touched, and neither are its prices: an admin may have
     * changed or archived them.
     *
     * @return list<Plan> The plans that were created by this call.
     */
    public function seedPaidPlans(): array
    {
        $created = [];

        foreach (self::PAID_PLANS as $key => $definition) {
            $plan = Plan::query()->firstOrCreate(['key' => $key], [
                'name' => $definition['name'],
                'description' => $definition['description'],
                'tier' => $definition['tier'],
                'status' => PlanStatus::Active,
                'is_public' => true,
                'is_default' => false,
                'trial_days' => $definition['trial_days'],
                'entitlements' => $definition['entitlements'],
                'sort' => $definition['tier'],
            ]);

            if (! $plan->wasRecentlyCreated) {
                continue;
            }

            foreach ($definition['prices'] as $currency => $amounts) {
                foreach ($amounts as $interval => $amount) {
                    $plan->prices()->create([
                        'currency' => $currency,
                        'interval' => $interval,
                        'amount_minor' => $amount,
                        'tax_inclusive' => false,
                        'status' => 'active',
                    ]);
                }
            }

            $created[] = $plan;
        }

        return $created;
    }
}
