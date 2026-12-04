<?php

namespace App\Actions\Series;

use App\Actions\Posts\SavePost;
use App\Actions\Posts\SchedulePost;
use App\Exceptions\EntitlementException;
use App\Exceptions\Posts\PostException;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\User;
use App\Posts\PostAccess;
use App\Posts\SeriesTemplate;
use App\Posts\SlotAllocator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes the next occurrences of a repeating post ahead of time: a rolling
 * window (docs/ARCHITECTURE.md section 6.2). Each occurrence is an ordinary
 * post, written and scheduled through the same actions a person uses, so
 * it is validated against its channels and counts against the monthly post
 * allowance like any post.
 *
 * Safe to run any number of times: the series remembers how far it got,
 * and the unique index on (`series_id`, `occurrence_at`) refuses a second
 * post for the same occurrence. A skipped (deleted) occurrence still holds
 * its place, so it is not written again.
 *
 * An occurrence that does not fit a channel, or does not fit the plan any
 * more, is kept as a draft for a person to look at.
 *
 * A series that takes queue slots (`uses_queue`) has an occurrence per day
 * instead of per moment: its post goes into the next free slot of each
 * channel on or after that day, so two series, or a series and posts added
 * by hand, never land on the same slot.
 */
class MaterialiseSeries
{
    /** Occurrences are written up to this many days ahead. */
    public const WINDOW_DAYS = 30;

    /** At most this many occurrences of one series wait at a time. */
    public const MAX_PENDING = 10;

    private const QUEUE_ATTEMPTS = 3;

    public function __construct(
        private SavePost $save,
        private SchedulePost $schedule,
    ) {}

    /**
     * Every active series that may have something to write.
     *
     * @return int How many occurrences were written.
     */
    public function all(): int
    {
        $created = 0;

        PostSeries::query()
            ->where('status', PostSeries::ACTIVE)
            ->where(fn ($query) => $query
                ->whereNull('materialized_until')
                ->orWhere('materialized_until', '<', CarbonImmutable::now()->addDays(self::WINDOW_DAYS)))
            ->orderBy('id')
            ->pluck('id')
            ->each(function (string $id) use (&$created) {
                // One series that cannot be written must not stop the others.
                $created += (int) rescue(fn () => $this->handle($id), 0);
            });

        return $created;
    }

    /**
     * @return int How many occurrences were written.
     */
    public function handle(PostSeries|string $series): int
    {
        $id = $series instanceof PostSeries ? $series->id : $series;

        return DB::transaction(function () use ($id) {
            $series = PostSeries::query()->whereKey($id)->lockForUpdate()->first();

            if ($series === null || ! $series->isActive()) {
                return 0;
            }

            $now = CarbonImmutable::now();
            $until = $now->addDays(self::WINDOW_DAYS);
            $rule = $series->rule();

            // Never write an occurrence in the past: time the series slept through is skipped.
            // A series that takes queue slots counts in days, and today is not over yet.
            $floor = $series->uses_queue ? $now->setTimezone($series->timezone)->startOfDay()->subSecond()->utc() : $now;

            $after = $series->materialized_until !== null && $series->materialized_until->greaterThan($floor)
                ? CarbonImmutable::instance($series->materialized_until)
                : $floor;

            $pending = Post::query()->where('series_id', $series->id)->where('occurrence_at', '>', $now)->count();
            $created = 0;

            while ($pending < self::MAX_PENDING && ! $this->isFull($series)) {
                $at = $rule->between($after, $until, 1)[0] ?? null;

                if ($at === null) {
                    break;
                }

                $after = $at;
                $series->materialized_until = $at;

                if ($this->exists($series, $at) || ! $this->write($series, $at)) {
                    continue;
                }

                $series->occurrences_created++;
                $created++;
                $pending++;
            }

            // Nothing more will ever come and nothing is waiting: the series is over.
            // Until then it stays active, so what is waiting can still be changed or stopped.
            if ($pending === 0 && ($this->isFull($series) || $rule->next($after) === null)) {
                $series->status = PostSeries::ENDED;
            }

            $series->save();

            return $created;
        });
    }

    private function isFull(PostSeries $series): bool
    {
        return $series->max_occurrences !== null && $series->occurrences_created >= $series->max_occurrences;
    }

    /**
     * Whether the series already has a post for that day, a skipped
     * (deleted) or hand-edited one included.
     */
    private function exists(PostSeries $series, CarbonImmutable $at): bool
    {
        $day = $at->setTimezone($series->timezone)->startOfDay();

        return Post::withTrashed()
            ->where('series_id', $series->id)
            ->where('occurrence_at', '>=', $day->utc())
            ->where('occurrence_at', '<', $day->addDay()->utc())
            ->exists();
    }

    /**
     * Write one occurrence and give it its time.
     */
    private function write(PostSeries $series, CarbonImmutable $at): bool
    {
        $actor = $this->actor($series);
        $template = SeriesTemplate::forOccurrence($series);

        if ($actor === null || $template['targets'] === []) {
            return false;
        }

        try {
            return DB::transaction(function () use ($series, $actor, $template, $at) {
                $post = $this->save->handle($actor, $series->team, $template);

                $post->forceFill(['origin' => 'series', 'series_id' => $series->id, 'occurrence_at' => $at])->save();

                try {
                    if ($series->uses_queue) {
                        $this->queue($series, $actor, $post, $at);
                    } else {
                        $this->schedule->handle($actor, $post, $at->toIso8601String(), $series->timezone);
                    }
                } catch (PostException|EntitlementException|ValidationException) {
                    // It does not fit a channel or the plan, or its channels have no free slot: it stays a draft for a person to look at.
                }

                return true;
            });
        } catch (UniqueConstraintViolationException|ValidationException|AuthorizationException) {
            // Already written by another run, or its content can no longer be saved (a file left the library).
            return false;
        }
    }

    /**
     * Put an occurrence into the next free queue slot of each of its
     * channels, on or after its day. Slots are handed out under a lock on
     * the channel; should another request still take the same slot, the
     * unique index refuses this one and it looks again.
     *
     * @throws PostException|EntitlementException|ValidationException
     */
    private function queue(PostSeries $series, User $actor, Post $post, CarbonImmutable $day): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                // A transaction of its own, so a refused slot does not spoil the occurrence that was just written.
                DB::transaction(fn () => SlotAllocator::startingFrom(
                    $day,
                    fn () => $this->schedule->handle($actor, $post, null, $series->timezone, null, queue: true),
                ));

                return;
            } catch (UniqueConstraintViolationException $taken) {
                if ($attempt >= self::QUEUE_ATTEMPTS) {
                    // It stays a draft, like an occurrence that found no free slot.
                    return;
                }
            }
        }
    }

    /**
     * Who the occurrences are written as: the person who made the series
     * while they may still publish here, else the workspace's owner.
     */
    private function actor(PostSeries $series): ?User
    {
        $team = $series->team;

        foreach ([$series->creator, $team->owner()] as $candidate) {
            if ($candidate instanceof User && PostAccess::for($candidate, $team)->canPublish()) {
                return $candidate;
            }
        }

        return null;
    }
}
