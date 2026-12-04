<?php

namespace App\Posts;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;

/**
 * When a repeating post repeats: every N days, every N weeks on chosen
 * weekdays, or every N months on a day of the month, at a wall clock time
 * in one timezone.
 *
 * The time is a wall clock time, so "09:00" stays 09:00 across a daylight
 * saving change. On the day the clocks go forward, a time inside the
 * missing hour runs right after it; on the day they go back, a time inside
 * the repeated hour runs once, the first time.
 */
final readonly class SeriesRule
{
    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const MONTHLY = 'monthly';

    public const FREQUENCIES = [self::DAILY, self::WEEKLY, self::MONTHLY];

    public const MAX_INTERVAL = 12;

    private const DAY_NAMES = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    /**
     * @param  list<int>  $weekdays  ISO weekdays, 1 (Monday) to 7 (Sunday). Weekly only; empty = the weekday of `$startsOn`.
     * @param  int|null  $monthDay  Monthly only; null = the day of `$startsOn`. A shorter month uses its last day.
     * @param  string  $localTime  "HH:MM"
     * @param  string  $startsOn  "YYYY-MM-DD" in `$timezone`
     * @param  string|null  $endsOn  The last day an occurrence may fall on.
     */
    public function __construct(
        public string $frequency,
        public int $interval,
        public array $weekdays,
        public ?int $monthDay,
        public string $localTime,
        public string $timezone,
        public string $startsOn,
        public ?string $endsOn = null,
    ) {}

    /**
     * Occurrences later than `$after` and not later than `$until`, oldest
     * first, in UTC.
     *
     * @return list<CarbonImmutable>
     */
    public function between(?CarbonImmutable $after, CarbonImmutable $until, int $limit = 100): array
    {
        $start = $this->noon($this->startsOn);
        $day = $start;

        if ($after !== null) {
            $from = $this->noon($after->setTimezone($this->timezone)->toDateString());
            $day = $from->greaterThan($start) ? $from : $start;
        }

        $last = $this->noon($until->setTimezone($this->timezone)->toDateString());

        if ($this->endsOn !== null) {
            $end = $this->noon($this->endsOn);
            $last = $end->lessThan($last) ? $end : $last;
        }

        $found = [];

        for (; $day->lessThanOrEqualTo($last) && count($found) < $limit; $day = $day->addDay()) {
            if (! $this->fallsOn($day, $start)) {
                continue;
            }

            $at = self::instant($day->toDateString(), $this->localTime, $this->timezone);

            if ($after !== null && $at->lessThanOrEqualTo($after)) {
                continue;
            }

            if ($at->greaterThan($until)) {
                break;
            }

            $found[] = $at;
        }

        return $found;
    }

    /**
     * The first occurrence of all.
     */
    public function first(): ?CarbonImmutable
    {
        return $this->between(null, $this->noon($this->startsOn)->addMonths(self::MAX_INTERVAL + 1)->utc(), 1)[0] ?? null;
    }

    /**
     * The occurrence after `$after`, looking a little over one interval ahead.
     */
    public function next(CarbonImmutable $after): ?CarbonImmutable
    {
        return $this->between($after, $after->addMonths(self::MAX_INTERVAL + 1), 1)[0] ?? null;
    }

    /**
     * "Weekly on Mon, Thu at 09:00".
     */
    public function summary(): string
    {
        $every = fn (string $one, string $unit) => $this->interval === 1 ? $one : "Every {$this->interval} {$unit}";

        $text = match ($this->frequency) {
            self::WEEKLY => $every('Weekly', 'weeks').' on '.implode(', ', array_map(fn (int $day) => self::DAY_NAMES[$day], $this->effectiveWeekdays())),
            self::MONTHLY => $every('Monthly', 'months').' on day '.$this->effectiveMonthDay(),
            default => $every('Daily', 'days'),
        };

        return "{$text} at {$this->localTime}";
    }

    /**
     * @return list<int>
     */
    public function effectiveWeekdays(): array
    {
        $days = array_values(array_unique(array_filter(array_map('intval', $this->weekdays), fn (int $day) => $day >= 1 && $day <= 7)));
        sort($days);

        return $days === [] ? [$this->noon($this->startsOn)->isoWeekday()] : $days;
    }

    public function effectiveMonthDay(): int
    {
        return $this->monthDay ?? $this->noon($this->startsOn)->day;
    }

    /**
     * A wall clock time on a day in a timezone, as an instant in UTC.
     */
    public static function instant(string $date, string $time, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::instance(new DateTimeImmutable("{$date} {$time}", new DateTimeZone($timezone)))->utc();
    }

    private function fallsOn(CarbonImmutable $day, CarbonImmutable $start): bool
    {
        $interval = max(1, $this->interval);
        $days = (int) round(($day->getTimestamp() - $start->getTimestamp()) / 86400);

        if ($this->frequency === self::WEEKLY) {
            $weeks = intdiv($days + $start->isoWeekday() - 1, 7);

            return in_array($day->isoWeekday(), $this->effectiveWeekdays(), true) && $weeks % $interval === 0;
        }

        if ($this->frequency === self::MONTHLY) {
            $months = ($day->year - $start->year) * 12 + $day->month - $start->month;

            return $day->day === min($this->effectiveMonthDay(), $day->daysInMonth) && $months % $interval === 0;
        }

        return $days % $interval === 0;
    }

    /**
     * Noon of a day in the rule's timezone: a time no daylight saving change removes.
     */
    private function noon(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse("{$date} 12:00:00", $this->timezone);
    }
}
