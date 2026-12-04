<?php

namespace App\Insights;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * The days a report covers, in the workspace's timezone. `from` and `to`
 * are the start of the first and of the last day, both included.
 */
final readonly class DateRange
{
    public const PRESETS = ['7d', '30d', '90d', 'this_month', 'last_month', 'custom'];

    public const DEFAULT_PRESET = '30d';

    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public string $preset = 'custom',
    ) {}

    /**
     * The range a request asks for: a preset, or `from` and `to` as
     * `Y-m-d`. Anything that does not make sense falls back to the last 30
     * days; a range that is too long is cut at its start. Never ends after
     * today.
     */
    public static function resolve(?string $preset, ?string $from, ?string $to, string $timezone, ?CarbonImmutable $now = null): self
    {
        $today = ($now ?? CarbonImmutable::now())->setTimezone($timezone)->startOfDay();
        $preset = in_array($preset, self::PRESETS, true) ? $preset : ($from !== null && $to !== null ? 'custom' : self::DEFAULT_PRESET);

        if ($preset === 'custom') {
            $start = self::day($from, $timezone);
            $end = self::day($to, $timezone);

            if ($start === null || $end === null || $start->greaterThan($end)) {
                return self::resolve(self::DEFAULT_PRESET, null, null, $timezone, $now);
            }

            $end = $end->greaterThan($today) ? $today : $end;
            $start = $start->greaterThan($end) ? $end : $start;
            $earliest = $end->subDays(InsightsPolicy::maxRangeDays() - 1);

            return new self($start->lessThan($earliest) ? $earliest : $start, $end, 'custom');
        }

        return match ($preset) {
            '7d' => new self($today->subDays(6), $today, $preset),
            '90d' => new self($today->subDays(89), $today, $preset),
            'this_month' => new self($today->startOfMonth(), $today, $preset),
            'last_month' => new self($today->startOfMonth()->subMonthNoOverflow(), $today->startOfMonth()->subDay()->startOfDay(), $preset),
            default => new self($today->subDays(29), $today, self::DEFAULT_PRESET),
        };
    }

    /**
     * How many days the range covers.
     */
    public function days(): int
    {
        return count($this->keys());
    }

    /**
     * The same number of days right before this range.
     */
    public function previous(): self
    {
        $days = $this->days();

        return new self($this->from->subDays($days), $this->from->subDay()->startOfDay(), 'custom');
    }

    public function fromKey(): string
    {
        return $this->from->format('Y-m-d');
    }

    public function toKey(): string
    {
        return $this->to->format('Y-m-d');
    }

    /**
     * Every day of the range as `Y-m-d`, oldest first.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = [];

        for ($day = $this->from; $day->lessThanOrEqualTo($this->to); $day = $day->addDay()->startOfDay()) {
            $keys[] = $day->format('Y-m-d');
        }

        return $keys;
    }

    /**
     * The first instant of the range, in UTC.
     */
    public function startsAt(): CarbonImmutable
    {
        return $this->from->utc();
    }

    /**
     * The first instant after the range, in UTC.
     */
    public function endsBefore(): CarbonImmutable
    {
        return $this->to->addDay()->startOfDay()->utc();
    }

    public function timezone(): string
    {
        return $this->from->getTimezone()->getName();
    }

    public function contains(string $day): bool
    {
        return $day >= $this->fromKey() && $day <= $this->toKey();
    }

    /**
     * @return array{preset: string, from: string, to: string, days: int, previous_from: string, previous_to: string, timezone: string}
     */
    public function toArray(): array
    {
        $previous = $this->previous();

        return [
            'preset' => $this->preset,
            'from' => $this->fromKey(),
            'to' => $this->toKey(),
            'days' => $this->days(),
            'previous_from' => $previous->fromKey(),
            'previous_to' => $previous->toKey(),
            'timezone' => $this->timezone(),
        ];
    }

    private static function day(?string $value, string $timezone): ?CarbonImmutable
    {
        if ($value === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone);
        } catch (Throwable) {
            return null;
        }

        // "2026-02-31" parses into March: refuse what does not read back the same.
        return $day instanceof CarbonImmutable && $day->format('Y-m-d') === $value ? $day : null;
    }
}
