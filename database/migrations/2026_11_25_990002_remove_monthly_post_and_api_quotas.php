<?php

use App\Entitlements\Limit;
use App\Models\Plan;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * The placeholder values the seeder used to write, per plan and limit.
     *
     * @var array<string, array<string, list<int>>>
     */
    private const OLD_DEFAULTS = [
        'api.calls_monthly' => ['free' => [0, 1000], 'pro' => [10000], 'team' => [100000]],
        'posts.monthly' => ['free' => [30], 'pro' => [1000], 'team' => [5000]],
    ];

    /**
     * Owner decision 2026-11-25: no monthly quota on API and MCP calls and
     * unlimited posts, on every plan. The per-minute rate limits hold abuse.
     * Only a plan still on its old seeded value changes: a number an admin
     * chose stays.
     */
    public function up(): void
    {
        foreach ([Limit::ApiCallsMonthly, Limit::PostsMonthly] as $limit) {
            foreach (self::OLD_DEFAULTS[$limit->value] as $key => $oldValues) {
                $plan = Plan::query()->where('key', $key)->first();

                if ($plan === null) {
                    continue;
                }

                $entitlements = $plan->entitlements ?? [];
                $current = $entitlements[$limit->value] ?? null;

                if ($current === null || ! in_array((int) $current, $oldValues, true)) {
                    continue;
                }

                $entitlements[$limit->value] = null;
                $plan->forceFill(['entitlements' => $entitlements])->save();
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
