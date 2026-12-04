<?php

namespace App\Posts;

use App\Models\PostSeries;
use Carbon\CarbonImmutable;

/**
 * The JSON shape of a repeating post's rule, for the composer, the Plan
 * screen and later the public API (docs/API.md section 4.9). Mirrored by
 * `PostSeriesData` in `resources/js/types/posts.ts`.
 */
final class SeriesPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function one(PostSeries $series, PostAccess $access): array
    {
        $rule = $series->rule();
        $manage = $access->canPublish() && $series->team_id === $access->team->id;

        return [
            'id' => $series->id,
            'status' => $series->status,
            // A series that takes queue slots has days, not a time of its own.
            'summary' => $series->uses_queue ? preg_replace('/ at \d{2}:\d{2}$/', ', next free slot', $rule->summary()) : $rule->summary(),
            'uses_queue' => $series->uses_queue,
            'frequency' => $series->frequency,
            'interval' => $series->interval,
            'weekdays' => $series->frequency === SeriesRule::WEEKLY ? $rule->effectiveWeekdays() : [],
            'month_day' => $series->frequency === SeriesRule::MONTHLY ? $rule->effectiveMonthDay() : null,
            'time' => $series->local_time,
            'timezone' => $series->timezone,
            'starts_on' => $series->starts_on->toDateString(),
            'ends' => [
                'type' => $series->max_occurrences !== null ? 'after_count' : ($series->ends_on !== null ? 'on_date' : 'never'),
                'count' => $series->max_occurrences,
                'at' => $series->ends_on?->toDateString(),
            ],
            'occurrences_created' => $series->occurrences_created,
            // The next occurrence by the rule alone; null once the series is over.
            'next_run_at' => $series->isActive() ? self::next($series, $rule)?->toIso8601String() : null,
            'can' => [
                'update' => $manage && $series->status !== PostSeries::ENDED,
                'stop' => $manage && $series->status !== PostSeries::ENDED,
            ],
            'created_at' => $series->created_at?->toIso8601String(),
            'updated_at' => $series->updated_at?->toIso8601String(),
        ];
    }

    private static function next(PostSeries $series, SeriesRule $rule): ?CarbonImmutable
    {
        if ($series->max_occurrences !== null && $series->occurrences_created >= $series->max_occurrences) {
            return null;
        }

        return $rule->next(CarbonImmutable::now());
    }
}
