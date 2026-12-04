<?php

namespace App\Insights;

/**
 * The numbers the insights sync and reports run on (config/insights.php).
 */
final class InsightsPolicy
{
    public static function queue(): string
    {
        return (string) config('insights.queue', 'default');
    }

    public static function syncEveryHours(): int
    {
        return max(1, (int) config('insights.sync_every_hours', 20));
    }

    public static function retryAfterMinutes(): int
    {
        return max(1, (int) config('insights.retry_after_minutes', 55));
    }

    public static function refreshCooldown(): int
    {
        return max(0, (int) config('insights.refresh_cooldown', 900));
    }

    public static function backfillDays(): int
    {
        return max(0, (int) config('insights.backfill_days', 90));
    }

    public static function rateLimitDefaultWait(): int
    {
        return max(60, (int) config('insights.rate_limit_default_wait', 900));
    }

    public static function maxRangeDays(): int
    {
        return max(1, (int) config('insights.max_range_days', 366));
    }

    public static function maxReportPosts(): int
    {
        return max(1, (int) config('insights.max_report_posts', 2000));
    }

    public static function minHistoryDays(): int
    {
        return max(1, (int) config('insights.min_history_days', 30));
    }

    public static function pruneMarginDays(): int
    {
        return max(1, (int) config('insights.prune_margin_days', 30));
    }

    public static function pruneChunk(): int
    {
        return max(100, (int) config('insights.prune_chunk', 5000));
    }

    public static function bestTimeLookbackDays(): int
    {
        return max(7, (int) config('insights.best_time.lookback_days', 90));
    }

    public static function bestTimeSettleHours(): int
    {
        return max(0, (int) config('insights.best_time.settle_hours', 48));
    }

    public static function bestTimeMinPosts(): int
    {
        return max(1, (int) config('insights.best_time.min_posts', 10));
    }

    public static function bestTimeMinCellPosts(): int
    {
        return max(1, (int) config('insights.best_time.min_cell_posts', 2));
    }

    public static function bestTimeTop(): int
    {
        return max(1, (int) config('insights.best_time.top', 5));
    }

    public static function bestTimeMaxPosts(): int
    {
        return max(1, (int) config('insights.best_time.max_posts', 5000));
    }
}
