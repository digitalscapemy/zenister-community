<?php

namespace App\Posts;

use App\Models\Team;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Turns the time a person picked into the instant a post goes out.
 *
 * Times are stored in UTC, next to the IANA timezone they were picked in.
 * A time with an offset ("2026-12-01T01:00:00Z", "...+08:00") is an exact
 * instant. A time without one ("2026-12-01T09:00") is a wall clock time in
 * the given timezone:
 *   - a time that does not exist that day (clocks go forward) is refused;
 *   - a time that happens twice (clocks go back) means the first one.
 */
final class ScheduleTime
{
    private const HAS_OFFSET = '/(Z|[+-]\d{2}:?\d{2})$/i';

    private const WALL_CLOCK = '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(:\d{2})?$/';

    /**
     * The timezone to use: the requested one when it is a real IANA name,
     * else the workspace's, else UTC.
     */
    public static function zone(Team $team, ?string $requested = null): string
    {
        foreach ([$requested, $team->getAttribute('timezone')] as $candidate) {
            if (is_string($candidate) && self::isZone($candidate)) {
                return $candidate;
            }
        }

        return 'UTC';
    }

    public static function isZone(string $timezone): bool
    {
        return $timezone !== '' && in_array($timezone, DateTimeZone::listIdentifiers(), true);
    }

    /**
     * The instant, in UTC.
     *
     * @param  string  $field  The request field errors are reported on.
     *
     * @throws ValidationException
     */
    public static function resolve(string $at, string $timezone, string $field = 'at'): CarbonImmutable
    {
        $at = trim($at);

        try {
            if (preg_match(self::HAS_OFFSET, $at) === 1) {
                return CarbonImmutable::instance(new DateTimeImmutable($at))->utc();
            }

            if (preg_match(self::WALL_CLOCK, $at, $parts) !== 1) {
                throw ValidationException::withMessages([$field => 'Enter the time as 2026-12-01T09:00.']);
            }

            $wanted = "{$parts[1]}T{$parts[2]}";
            $local = new DateTimeImmutable($wanted.($parts[3] ?? ':00'), new DateTimeZone($timezone));
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw ValidationException::withMessages([$field => 'That is not a time we can read.']);
        }

        // PHP moves a wall clock time that does not exist forward by the gap.
        if ($local->format('Y-m-d\TH:i') !== $wanted) {
            throw ValidationException::withMessages([
                $field => "That time does not exist on that day in {$timezone}: the clocks go forward. Pick another time.",
            ]);
        }

        return CarbonImmutable::instance($local)->utc();
    }

    /**
     * The first instant of a calendar day in a timezone, in UTC.
     */
    public static function startOfDay(string $date, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::parse($date, $timezone)->startOfDay()->utc();
    }
}
