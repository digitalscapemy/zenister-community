<?php

namespace App\Posts;

use App\Enums\PostTargetStatus;
use App\Exceptions\Posts\NoQueueSlots;
use App\Models\Channel;
use App\Models\PostTarget;
use App\Models\QueueSlot;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A channel's queue: its weekly slots turned into real instants, and which
 * of those are still free (docs/ARCHITECTURE.md section 6.1).
 *
 * Slots are wall clock times in the workspace's timezone, so "09:00" stays
 * 09:00 across a daylight saving change. On the day the clocks go forward a
 * slot inside the missing hour runs right after it; on the day they go back
 * a slot inside the repeated hour runs once, the first time.
 *
 * A slot is taken while a target that is scheduled, being published or
 * published sits in it. Drafts and failed targets do not hold a slot. The
 * unique index on (`channel_id`, `slot_at`) is the safety net under this.
 */
class SlotAllocator
{
    /** How far ahead a free slot is looked for. */
    public const HORIZON_DAYS = 90;

    /** Statuses that do not hold a slot. The same list as the unique index. */
    public const FREE_STATUSES = [PostTargetStatus::Draft, PostTargetStatus::Failed, PostTargetStatus::Removed];

    /** While set, no slot before this instant is handed out by `claim()`. See `startingFrom()`. */
    private static ?CarbonImmutable $floor = null;

    /**
     * Run `$do` with every slot it claims being on or after `$from`. This
     * is how an occurrence of a repeating post takes "the next free slot
     * on or after its day": the post is queued the usual way
     * (SchedulePost, queue mode) and only the earliest slot differs.
     *
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     */
    public static function startingFrom(CarbonImmutable $from, Closure $do): mixed
    {
        $before = self::$floor;
        self::$floor = $from;

        try {
            return $do();
        } finally {
            self::$floor = $before;
        }
    }

    /**
     * The channel's weekly slots, Monday first.
     *
     * @return list<array{weekday: int, time: string}>
     */
    public function slots(Channel $channel): array
    {
        return array_values(QueueSlot::query()
            ->where('channel_id', $channel->id)
            ->where('active', true)
            ->orderBy('weekday')
            ->orderBy('local_time')
            ->get()
            ->map(fn (QueueSlot $slot) => ['weekday' => $slot->weekday, 'time' => $slot->local_time])
            ->all());
    }

    /**
     * The next free slots of a channel after `$from` (default: now), in UTC.
     *
     * @param  list<string>  $ignoreTargets  Targets whose own slot counts as free (they are being moved).
     * @return list<CarbonImmutable>
     */
    public function upcoming(Channel $channel, int $count = 1, ?CarbonImmutable $from = null, array $ignoreTargets = []): array
    {
        $slots = $this->slots($channel);

        if ($slots === [] || $count < 1) {
            return [];
        }

        $from = ($from ?? CarbonImmutable::now())->utc();
        $timezone = ScheduleTime::zone($channel->team);
        $zone = new DateTimeZone($timezone);

        $taken = [];

        PostTarget::query()
            ->where('channel_id', $channel->id)
            ->whereNotNull('slot_at')
            ->where('slot_at', '>', $from)
            ->whereNotIn('status', array_map(fn (PostTargetStatus $status) => $status->value, self::FREE_STATUSES))
            ->when($ignoreTargets !== [], fn ($query) => $query->whereNotIn('id', $ignoreTargets))
            ->pluck('slot_at')
            ->each(function ($at) use (&$taken) {
                $taken[CarbonImmutable::parse($at)->getTimestamp()] = true;
            });

        $byWeekday = [];

        foreach ($slots as $slot) {
            $byWeekday[$slot['weekday']][] = $slot['time'];
        }

        $free = [];
        // Noon, so adding a day never lands on a time a daylight saving change removed.
        $day = $from->setTimezone($timezone)->setTime(12, 0);

        for ($i = 0; $i <= self::HORIZON_DAYS && count($free) < $count; $i++, $day = $day->addDay()) {
            foreach ($byWeekday[$day->isoWeekday()] ?? [] as $time) {
                $at = CarbonImmutable::instance(new DateTimeImmutable($day->format('Y-m-d').' '.$time, $zone))->utc();
                $key = $at->getTimestamp();

                // Marking it taken also drops a second slot the clock change moved onto the same instant.
                if ($at->lessThanOrEqualTo($from) || isset($taken[$key])) {
                    continue;
                }

                $taken[$key] = true;
                $free[] = $at;
            }
        }

        sort($free);

        return array_slice($free, 0, $count);
    }

    public function next(Channel $channel, ?CarbonImmutable $from = null): ?CarbonImmutable
    {
        return $this->upcoming($channel, 1, $from)[0] ?? null;
    }

    /**
     * How many targets are waiting in the channel's queue.
     */
    public function waiting(Channel $channel): int
    {
        return PostTarget::query()
            ->where('channel_id', $channel->id)
            ->whereNotNull('slot_at')
            ->whereIn('status', [PostTargetStatus::Scheduled->value, PostTargetStatus::Queued->value])
            ->count();
    }

    /**
     * The next free slot for each target, one channel at a time under a
     * lock on the channel row so two people adding to the same queue are
     * served one after the other. Call inside a transaction.
     *
     * @param  iterable<PostTarget>  $targets
     * @return array<string, CarbonImmutable> By target ID.
     *
     * @throws NoQueueSlots
     */
    public function claim(Team $team, iterable $targets, ?CarbonImmutable $from = null): array
    {
        if (self::$floor !== null) {
            $from = ($from ?? CarbonImmutable::now())->max(self::$floor);
        }

        $claimed = [];
        $empty = [];
        $full = [];

        foreach ($targets as $target) {
            $channel = Channel::query()->where('team_id', $team->id)->lockForUpdate()->find($target->channel_id);

            if ($channel === null) {
                continue;
            }

            $slot = $this->upcoming($channel, 1, $from, [$target->id])[0] ?? null;

            if ($slot !== null) {
                $claimed[$target->id] = $slot;
            } elseif ($this->slots($channel) === []) {
                $empty[$channel->id] = $channel->name;
            } else {
                $full[$channel->id] = $channel->name;
            }
        }

        if ($empty !== []) {
            throw new NoQueueSlots(array_keys($empty), 'No queue slots are set up for '.implode(', ', $empty).'. Add slots on the Channels screen first.');
        }

        if ($full !== []) {
            throw new NoQueueSlots(array_keys($full), 'Every queue slot of '.implode(', ', $full).' is taken for the next '.self::HORIZON_DAYS.' days.');
        }

        return $claimed;
    }
}
