<?php

namespace App\Flows;

use App\Models\FlowRun;
use Carbon\CarbonImmutable;

/**
 * The most runs one flow may start within an hour (`flows.max_runs_per_hour`).
 *
 * A run takes its place when it is admitted (`flow_runs.admitted_at`). A
 * run that finds every place taken is not lost: it waits, without a place,
 * until one frees up (FlowRunner admits it then). Test runs and skipped
 * runs never take a place.
 */
final class HourlyLimit
{
    public static function limit(): int
    {
        return max(1, (int) config('flows.max_runs_per_hour'));
    }

    /**
     * How many places of the last hour are taken.
     */
    public static function used(string $flowId): int
    {
        return FlowRun::query()
            ->where('flow_id', $flowId)
            ->where('is_test', false)
            ->where('admitted_at', '>=', now()->subHour())
            ->where('status', '!=', RunStatus::Skipped->value)
            ->count();
    }

    public static function isFull(string $flowId): bool
    {
        return self::used($flowId) >= self::limit();
    }

    /**
     * Whether runs of the flow already wait for a place. A new one then
     * joins the line behind them, so they go in the order they came.
     */
    public static function hasWaiting(string $flowId): bool
    {
        return FlowRun::query()
            ->where('flow_id', $flowId)
            ->where('is_test', false)
            ->whereNull('admitted_at')
            ->where('status', RunStatus::Pending->value)
            ->exists();
    }

    /**
     * When the next place frees up: an hour after the oldest run that
     * still holds one, and never sooner than a minute from now.
     */
    public static function freeAt(string $flowId): CarbonImmutable
    {
        $oldest = FlowRun::query()
            ->where('flow_id', $flowId)
            ->where('is_test', false)
            ->where('admitted_at', '>=', now()->subHour())
            ->where('status', '!=', RunStatus::Skipped->value)
            ->min('admitted_at');

        $soonest = CarbonImmutable::now()->addMinute();

        if ($oldest === null) {
            return $soonest;
        }

        return CarbonImmutable::parse((string) $oldest)->addHour()->addSecond()->max($soonest);
    }
}
