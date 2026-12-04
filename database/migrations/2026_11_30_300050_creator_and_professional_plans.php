<?php

use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Models\Plan;
use Database\Seeders\PlanSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Owner decisions 2026-11-27: Free gets the Inbox and one workspace; the
     * placeholder paid plans "pro" and "team" become Creator and Professional,
     * priced in USD (with MYR for FPX through CHIP).
     *
     * PlanSeeder never touches a plan that already exists, so existing
     * databases are brought in line here. The old prices are archived, not
     * changed, so nobody already subscribed has their bill moved.
     */
    public function up(): void
    {
        $free = Plan::query()->where('key', 'free')->first();

        if ($free !== null) {
            $entitlements = $free->entitlements ?? [];
            $entitlements[Feature::Inbox->value] = true;
            $entitlements[Limit::Workspaces->value] = PlanSeeder::FREE_PLAN_ENTITLEMENTS[Limit::Workspaces->value];
            $free->forceFill(['entitlements' => $entitlements])->save();
        }

        foreach (['pro' => 'creator', 'team' => 'professional'] as $old => $new) {
            $definition = PlanSeeder::PAID_PLANS[$new];
            $plan = Plan::query()->where('key', $old)->first();

            if ($plan === null || Plan::query()->where('key', $new)->exists()) {
                continue;
            }

            $plan->forceFill([
                'key' => $new,
                'name' => $definition['name'],
                'description' => $definition['description'],
                'entitlements' => $definition['entitlements'],
            ])->save();

            // Archived, never deleted: subscriptions, invoices and checkouts may point at them.
            $plan->prices()->where('status', 'active')->update(['status' => 'archived']);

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
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
