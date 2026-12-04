<?php

use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Models\Plan;
use Database\Seeders\PlanSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Every Free workspace gets MCP (owner decision 2026-11-25).
     *
     * PlanSeeder never touches a plan that already exists, so the Free plan in
     * an existing database is updated here. MCP tool calls count against the
     * monthly API calls, so a quota of 0 is raised to the seeder's value; a
     * quota an admin already changed is left alone.
     */
    public function up(): void
    {
        $plan = Plan::query()->where('key', 'free')->first();

        if ($plan === null) {
            return;
        }

        $entitlements = $plan->entitlements ?? [];
        $entitlements[Feature::Mcp->value] = true;

        if (($entitlements[Limit::ApiCallsMonthly->value] ?? 0) === 0) {
            $entitlements[Limit::ApiCallsMonthly->value] = PlanSeeder::FREE_PLAN_ENTITLEMENTS[Limit::ApiCallsMonthly->value];
        }

        $plan->forceFill(['entitlements' => $entitlements])->save();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
