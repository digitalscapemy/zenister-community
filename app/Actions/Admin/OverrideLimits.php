<?php

namespace App\Actions\Admin;

use App\Audit\Audit;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Set a workspace's entitlement overrides (`teams.limit_overrides`).
 *
 * Stored shape, read by App\Entitlements\TeamEntitlements:
 *
 *     { "channels.max": { "value": 25, "expires_at": "2027-01-31T00:00:00+00:00" },
 *       "inbox.access": { "value": true } }
 *
 * A limit value of null means unlimited.
 */
class OverrideLimits
{
    /**
     * Replace all overrides of the team.
     *
     * @param  array<int, array{key?: mixed, value?: mixed, expires_at?: mixed}>  $overrides
     */
    public function handle(Team $team, array $overrides, ?User $by = null): void
    {
        $stored = [];

        foreach ($overrides as $override) {
            $key = $override['key'] ?? null;

            if (! is_string($key) || ! in_array($key, self::keys(), true)) {
                continue;
            }

            $value = $override['value'] ?? null;

            $entry = [
                'value' => Feature::tryFrom($key) !== null
                    ? (bool) $value
                    : (blank($value) ? null : max(0, (int) $value)),
            ];

            if (filled($override['expires_at'] ?? null)) {
                $entry['expires_at'] = Carbon::parse($override['expires_at'])->toIso8601String();
            }

            $stored[$key] = $entry;
        }

        $before = $team->limit_overrides ?? [];

        DB::transaction(function () use ($team, $stored, $before, $by) {
            // Not mass assignable on purpose. Saving also clears cached entitlements.
            $team->forceFill(['limit_overrides' => $stored === [] ? null : $stored])->save();

            if ($before == $stored) {
                return;
            }

            Audit::admin('admin.workspace.limits_overridden', $team, [
                'before' => $before,
                'after' => $stored,
            ], team: $team, summary: $team->name, by: $by);
        });
    }

    /**
     * Entitlement keys that can be overridden.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return [
            ...array_column(Limit::cases(), 'value'),
            ...array_column(Feature::cases(), 'value'),
        ];
    }
}
