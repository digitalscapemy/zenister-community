<?php

namespace App\Batch;

/**
 * Reads the day and the time of a batch row. Strict on purpose: a date that
 * could be read two ways (01/02/2026) is not guessed, it is refused, so no
 * post goes out a month early.
 *
 * Days: 2026-12-01, 2026/12/01 or 2026.12.01. Times: 09:00, 9:00, 09:00:00,
 * 9:00 am, 9am, 5.30pm.
 */
final class BatchTime
{
    /**
     * The day as "2026-12-01", or null when it is not a real day written year first.
     */
    public static function date(string $value): ?string
    {
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', trim($value), $parts) !== 1) {
            return null;
        }

        [$year, $month, $day] = [(int) $parts[1], (int) $parts[2], (int) $parts[3]];

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * The time as "09:00" (24 hours), or null when it is not a time of day.
     */
    public static function time(string $value): ?string
    {
        $value = mb_strtolower(trim($value));

        if (preg_match('/^(\d{1,2})(?:[:.](\d{2}))?(?::(\d{2}))?\s*(am|pm|a\.m\.|p\.m\.)?$/', $value, $parts) !== 1) {
            return null;
        }

        $hour = (int) $parts[1];
        $minute = (int) ($parts[2] ?? 0);
        $meridiem = isset($parts[4]) ? $parts[4][0] : null;

        // "9" alone is not a time; "9am" and "9:00" are.
        if ($meridiem === null && ($parts[2] ?? '') === '') {
            return null;
        }

        if ($meridiem !== null) {
            if ($hour < 1 || $hour > 12) {
                return null;
            }

            $hour = $hour % 12 + ($meridiem === 'p' ? 12 : 0);
        }

        if ($hour > 23 || $minute > 59 || (int) ($parts[3] ?? 0) > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }

    /**
     * A cell holding both ("2026-12-01 09:00", "2026-12-01T09:00") as its
     * day and its time. What cannot be split comes back whole as the day,
     * so the row shows it and says it cannot be read.
     *
     * @return array{0: string, 1: string}
     */
    public static function split(string $value): array
    {
        $parts = preg_split('/[T\s]+/', trim($value), 2) ?: [];

        return [$parts[0] ?? '', trim($parts[1] ?? '')];
    }
}
