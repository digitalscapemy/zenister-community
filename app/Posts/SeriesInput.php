<?php

namespace App\Posts;

use Illuminate\Validation\Rule;

/**
 * The "repeat" part of a request (docs/API.md section 4.9):
 *
 *   frequency  daily | weekly | monthly
 *   interval   every N days, weeks or months (default 1)
 *   weekdays   weekly only: 1 (Monday) to 7 (Sunday)
 *   ends       { type: never } | { type: after_count, count } | { type: on_date, at: YYYY-MM-DD }
 */
final class SeriesInput
{
    public const MAX_OCCURRENCES = 500;

    /**
     * Validation rules, under a key prefix ("repeat." or "").
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $prefix, bool $required): array
    {
        return [
            "{$prefix}frequency" => [$required ? 'required' : 'sometimes', Rule::in(SeriesRule::FREQUENCIES)],
            "{$prefix}interval" => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.SeriesRule::MAX_INTERVAL],
            "{$prefix}weekdays" => ['sometimes', 'nullable', 'array', 'max:7'],
            "{$prefix}weekdays.*" => ['integer', 'min:1', 'max:7', 'distinct'],
            "{$prefix}ends" => ['sometimes', 'nullable', 'array'],
            "{$prefix}ends.type" => ["required_with:{$prefix}ends", Rule::in(['never', 'after_count', 'on_date'])],
            "{$prefix}ends.count" => ["required_if:{$prefix}ends.type,after_count", 'nullable', 'integer', 'min:1', 'max:'.self::MAX_OCCURRENCES],
            "{$prefix}ends.at" => ["required_if:{$prefix}ends.type,on_date", 'nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * How a series ends, as its two columns.
     *
     * @param  array<string, mixed>|null  $ends
     * @return array{ends_on: string|null, max_occurrences: int|null}
     */
    public static function ends(?array $ends): array
    {
        return match ($ends['type'] ?? 'never') {
            'after_count' => ['ends_on' => null, 'max_occurrences' => max(1, (int) ($ends['count'] ?? 1))],
            'on_date' => ['ends_on' => (string) ($ends['at'] ?? ''), 'max_occurrences' => null],
            default => ['ends_on' => null, 'max_occurrences' => null],
        };
    }

    /**
     * @return list<int>|null
     */
    public static function weekdays(mixed $weekdays): ?array
    {
        if (! is_array($weekdays) || $weekdays === []) {
            return null;
        }

        $days = array_values(array_unique(array_map('intval', $weekdays)));
        sort($days);

        return $days;
    }
}
