<?php

namespace App\Actions\Series;

use App\Actions\Posts\SchedulePost;
use App\Audit\Audit;
use App\Exceptions\PlanLimitReached;
use App\Exceptions\Posts\InvalidPostState;
use App\Exceptions\Posts\NoQueueSlots;
use App\Exceptions\Posts\PostValidationFailed;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\User;
use App\Posts\PostAccess;
use App\Posts\ScheduleTime;
use App\Posts\SeriesInput;
use App\Posts\SeriesRule;
use App\Posts\SeriesTemplate;
use App\Posts\SlotAllocator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Schedule a post and make it repeat (docs/API.md section 4.9).
 *
 * The post becomes the first occurrence of a new series: its content is
 * kept on the series as the template, and the following occurrences are
 * written ahead of time by MaterialiseSeries. The series repeats at the
 * wall clock time of `$at` in the workspace's timezone.
 *
 * The first occurrence is the first day on or after `$at` that the rule
 * allows: "weekly on Mon, Thu" picked on a Tuesday starts that Thursday.
 *
 * With `$queue`, the series has days but no time of its own: on each of
 * its days the post takes the next free queue slot of every channel, on
 * that day or after it ("Repeat" together with "Next free slot"). Only the
 * day of `$at` counts then.
 */
class StartSeries
{
    public function __construct(
        private SchedulePost $schedule,
        private MaterialiseSeries $materialise,
    ) {}

    /**
     * @param  string  $at  A wall clock time in `$timezone` ("2026-12-01T09:00") or an exact instant.
     * @param  array<string, mixed>  $repeat  See App\Posts\SeriesInput.
     * @param  bool  $queue  Each occurrence takes the next free queue slot on or after its day.
     *
     * @throws AuthorizationException|ValidationException|InvalidPostState|PostValidationFailed|PlanLimitReached|NoQueueSlots
     */
    public function handle(User $actor, Post $post, string $at, ?string $timezone, array $repeat, bool $queue = false): PostSeries
    {
        $team = $post->team;
        $access = PostAccess::for($actor, $team);
        $access->authorize($access->owns($post) && $access->canPublish());

        if ($post->series_id !== null) {
            throw new InvalidPostState('This post already repeats.');
        }

        // A series always runs on the workspace's clock, whatever timezone the time was picked in.
        $zone = ScheduleTime::zone($team);
        $local = ScheduleTime::resolve($at, ScheduleTime::zone($team, $timezone))->setTimezone($zone);

        $frequency = (string) ($repeat['frequency'] ?? '');

        if (! in_array($frequency, SeriesRule::FREQUENCIES, true)) {
            throw ValidationException::withMessages(['repeat.frequency' => 'Choose daily, weekly or monthly.']);
        }

        $ends = SeriesInput::ends($repeat['ends'] ?? null);

        $series = new PostSeries;
        $series->forceFill([
            'team_id' => $team->id,
            'frequency' => $frequency,
            'interval' => max(1, min(SeriesRule::MAX_INTERVAL, (int) ($repeat['interval'] ?? 1))),
            'weekdays' => $frequency === SeriesRule::WEEKLY ? SeriesInput::weekdays($repeat['weekdays'] ?? null) : null,
            'month_day' => $frequency === SeriesRule::MONTHLY ? $local->day : null,
            // A series that takes queue slots is about days: each one starts at midnight.
            'local_time' => $queue ? '00:00' : $local->format('H:i'),
            'uses_queue' => $queue,
            'timezone' => $zone,
            'starts_on' => $local->toDateString(),
            'ends_on' => $ends['ends_on'],
            'max_occurrences' => $ends['max_occurrences'],
            'created_by' => $actor->id,
        ]);

        $first = $series->rule()->first();

        if ($first === null) {
            throw ValidationException::withMessages(['repeat.ends.at' => 'The series ends before its first post. Pick a later end date.']);
        }

        if ($queue && $first->isBefore(CarbonImmutable::now($zone)->startOfDay())) {
            throw ValidationException::withMessages(['at' => 'That day has already passed.']);
        }

        if (! $queue && $first->isBefore(CarbonImmutable::now()->subMinute())) {
            throw ValidationException::withMessages(['at' => 'That time has already passed.']);
        }

        return DB::transaction(function () use ($actor, $post, $team, $series, $first, $zone, $queue) {
            $post = Post::query()->where('team_id', $team->id)->lockForUpdate()->findOrFail($post->id);

            if ($post->series_id !== null) {
                throw new InvalidPostState('This post already repeats.');
            }

            $series->template = SeriesTemplate::fromPost($post);
            $series->save();

            $post->forceFill(['series_id' => $series->id, 'occurrence_at' => $first, 'series_detached' => false])->save();

            if ($queue) {
                SlotAllocator::startingFrom($first, fn () => $this->schedule->handle($actor, $post, null, $zone, null, queue: true));
            } else {
                $this->schedule->handle($actor, $post, $first->toIso8601String(), $zone);
            }

            $series->forceFill(['occurrences_created' => 1, 'materialized_until' => $first])->save();

            Audit::record('series.created', $series, [
                'post_id' => $post->id,
                'rule' => $series->rule()->summary(),
                'uses_queue' => $series->uses_queue,
                'ends_on' => $series->ends_on?->toDateString(),
                'max_occurrences' => $series->max_occurrences,
            ], $team, actor: $actor);

            $this->materialise->handle($series);

            return $series->refresh();
        });
    }
}
