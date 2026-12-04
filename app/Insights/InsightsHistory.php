<?php

namespace App\Insights;

use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Models\Plan;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * How far back a workspace may look, from its plan (`insights.history_days`,
 * see App\Entitlements\Limit), and how long daily rows are kept at all.
 *
 * "N days" means today and the N - 1 days before it, in the workspace's
 * timezone: a plan with 90 days can open "Last 90 days".
 */
class InsightsHistory
{
    private const RETENTION_CACHE = 'insights:retention-days';

    /** Stored in the cache for "nothing is pruned" (null would read as a miss). */
    private const KEEP_EVERYTHING = -1;

    public function __construct(private Entitlements $entitlements) {}

    /**
     * Days of history the workspace's plan shows. Null = unlimited.
     *
     * A plan that has Insights but sets no number (or 0) still shows the
     * default range: `insights.min_history_days`.
     */
    public function days(Team $team): ?int
    {
        $limit = $this->entitlements->for($team)->limit(Limit::InsightsHistoryDays);

        return $limit === null ? null : max($limit, InsightsPolicy::minHistoryDays());
    }

    /**
     * The first day the workspace may look at, as `Y-m-d` in `$timezone`.
     * Null = no limit.
     */
    public function earliest(Team $team, string $timezone, ?CarbonImmutable $now = null): ?string
    {
        $days = $this->days($team);

        if ($days === null) {
            return null;
        }

        return ($now ?? CarbonImmutable::now())->setTimezone($timezone)->startOfDay()->subDays($days - 1)->format('Y-m-d');
    }

    public function allows(Team $team, DateRange $range, ?CarbonImmutable $now = null): bool
    {
        $earliest = $this->earliest($team, $range->timezone(), $now);

        return $earliest === null || $range->fromKey() >= $earliest;
    }

    /**
     * Refuse a range that starts before the plan's history.
     *
     * @throws HistoryLimitExceeded
     */
    public function ensure(Team $team, DateRange $range, ?CarbonImmutable $now = null): void
    {
        $earliest = $this->earliest($team, $range->timezone(), $now);

        if ($earliest !== null && $range->fromKey() < $earliest) {
            throw new HistoryLimitExceeded((int) $this->days($team), $earliest);
        }
    }

    /**
     * For the screen: the limit and the first day it allows.
     *
     * @return array{days: int|null, earliest: string|null}
     */
    public function toArray(Team $team, string $timezone, ?CarbonImmutable $now = null): array
    {
        return ['days' => $this->days($team), 'earliest' => $this->earliest($team, $timezone, $now)];
    }

    /**
     * How many days of daily rows are kept: the longest history any plan
     * or workspace override allows, plus a margin. Null = nothing is
     * deleted, because a plan or override is unlimited, or because nobody
     * has set the limit anywhere yet.
     */
    public function retentionDays(): ?int
    {
        $longest = null;

        $see = function (mixed $value) use (&$longest): bool {
            if ($value === null) {
                return false; // Unlimited: keep everything.
            }

            $longest = max($longest ?? 0, (int) $value);

            return true;
        };

        $key = Limit::InsightsHistoryDays->value;

        foreach (Plan::query()->get(['id', 'entitlements']) as $plan) {
            if (array_key_exists($key, $plan->entitlements) && ! $see($plan->entitlements[$key])) {
                return null;
            }
        }

        foreach (Team::query()->withTrashed()->whereNotNull('limit_overrides')->select(['id', 'limit_overrides'])->lazyById(500) as $team) {
            $override = $team->limit_overrides[$key] ?? null;

            if (! is_array($override) || ! array_key_exists('value', $override)) {
                continue;
            }

            $expiresAt = $override['expires_at'] ?? null;

            if (is_string($expiresAt) && Carbon::parse($expiresAt)->isPast()) {
                continue;
            }

            if (! $see($override['value'])) {
                return null;
            }
        }

        if ($longest === null) {
            return null;
        }

        return max($longest, InsightsPolicy::minHistoryDays()) + InsightsPolicy::pruneMarginDays();
    }

    /**
     * The first day (`Y-m-d`) that is certainly still stored, or null when
     * nothing is deleted. Reports use it so that a comparison is never made
     * against days that were pruned. Remembered for an hour.
     */
    public function keptSince(?CarbonImmutable $now = null): ?string
    {
        $days = Cache::remember(self::RETENTION_CACHE, 3600, fn () => $this->retentionDays() ?? self::KEEP_EVERYTHING);

        if ($days === self::KEEP_EVERYTHING) {
            return null;
        }

        // The prune cuts in UTC; one day of slack covers every timezone.
        return ($now ?? CarbonImmutable::now())->utc()->startOfDay()->subDays($days - 1)->format('Y-m-d');
    }

    /**
     * Forget the remembered retention (after plans change, and in tests).
     */
    public function flush(): void
    {
        Cache::forget(self::RETENTION_CACHE);
    }
}
