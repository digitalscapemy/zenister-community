<?php

namespace App\Actions\Series;

use App\Actions\Engine\ReturnTargetsToDraft;
use App\Audit\Audit;
use App\Events\Posts\PostDeleted;
use App\Exceptions\Posts\InvalidPostState;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\PostTarget;
use App\Models\User;
use App\Posts\PostAccess;
use App\Posts\SeriesInput;
use App\Posts\SeriesRule;
use App\Posts\SeriesTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Change a repeating post "from now on" (docs/API.md, E35).
 *
 * Input, all keys optional:
 *   frequency, interval, weekdays, ends   see App\Posts\SeriesInput
 *   time           "HH:MM", the wall clock time in the series' timezone
 *   uses_queue     true: each occurrence takes the next free queue slot on or after its day;
 *                  false: back to a fixed time, which `time` must then give
 *   from_post_id   take the content (text, media, channels) of this occurrence as the new template
 *   status         active | paused
 *
 * Only what has not happened yet changes: future occurrences that nobody
 * edited, moved or skipped by hand are removed and written again from the
 * new rule and content. Occurrences that went out, are going out, or were
 * touched by hand stay exactly as they are.
 */
class UpdateSeries
{
    public function __construct(
        private ReturnTargetsToDraft $toDraft,
        private MaterialiseSeries $materialise,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException|ValidationException|InvalidPostState
     */
    public function handle(User $actor, PostSeries $series, array $data): PostSeries
    {
        $team = $series->team;
        $access = PostAccess::for($actor, $team);
        $access->authorize($access->canPublish());

        return DB::transaction(function () use ($actor, $series, $team, $data) {
            $series = PostSeries::query()->where('team_id', $team->id)->lockForUpdate()->findOrFail($series->id);

            if ($series->status === PostSeries::ENDED) {
                throw new InvalidPostState('This series has ended and cannot be changed.');
            }

            $before = $series->rule()->summary();

            if (is_string($data['from_post_id'] ?? null)) {
                $source = Post::query()->where('team_id', $team->id)->where('series_id', $series->id)->find($data['from_post_id']);

                if ($source === null) {
                    throw ValidationException::withMessages(['from_post_id' => 'That post is not part of this series.']);
                }

                $series->template = SeriesTemplate::fromPost($source);
            }

            if (isset($data['frequency'])) {
                $series->frequency = (string) $data['frequency'];
            }

            if (isset($data['interval'])) {
                $series->interval = max(1, min(SeriesRule::MAX_INTERVAL, (int) $data['interval']));
            }

            if (array_key_exists('weekdays', $data) || isset($data['frequency'])) {
                $series->weekdays = $series->frequency === SeriesRule::WEEKLY
                    ? SeriesInput::weekdays($data['weekdays'] ?? $series->weekdays)
                    : null;
            }

            $series->month_day = $series->frequency === SeriesRule::MONTHLY
                ? ($series->month_day ?? $series->starts_on->day)
                : null;

            if (array_key_exists('uses_queue', $data) && $data['uses_queue'] !== null) {
                $queue = filter_var($data['uses_queue'], FILTER_VALIDATE_BOOLEAN);

                if (! $queue && $series->uses_queue && ! is_string($data['time'] ?? null)) {
                    throw ValidationException::withMessages(['time' => 'Set the time the posts go out at.']);
                }

                $series->uses_queue = $queue;
            }

            if ($series->uses_queue) {
                // A series that takes queue slots is about days: each one starts at midnight.
                $series->local_time = '00:00';
            } elseif (is_string($data['time'] ?? null)) {
                $series->local_time = $data['time'];
            }

            if (array_key_exists('ends', $data)) {
                $ends = SeriesInput::ends($data['ends']);

                $series->ends_on = $ends['ends_on'] === null ? null : CarbonImmutable::parse($ends['ends_on']);
                $series->max_occurrences = $ends['max_occurrences'];
            }

            if (in_array($data['status'] ?? null, [PostSeries::ACTIVE, PostSeries::PAUSED], true)) {
                $series->status = $data['status'];
            }

            $now = CarbonImmutable::now();
            $removed = $this->removeUntouched($series, $now);

            $series->occurrences_created = max(0, $series->occurrences_created - $removed);
            // Written again from here, by the new rule. A series that takes
            // queue slots counts in days, and today's was just removed with the rest.
            $series->materialized_until = $series->uses_queue
                ? $now->setTimezone($series->timezone)->startOfDay()->subSecond()->utc()
                : $now;
            $series->save();

            Audit::record('series.updated', $series, [
                'rule' => ['from' => $before, 'to' => $series->rule()->summary()],
                'status' => $series->status,
                'content_changed' => isset($data['from_post_id']),
                'occurrences_rewritten' => $removed,
            ], $team, actor: $actor);

            $this->materialise->handle($series);

            return $series->refresh();
        });
    }

    /**
     * Remove the future occurrences nobody touched by hand. They give
     * their place in the monthly post limit and their queue of work back,
     * and leave no trace: the same occurrence may be written again.
     */
    private function removeUntouched(PostSeries $series, CarbonImmutable $now): int
    {
        $removed = 0;

        $posts = Post::query()
            ->where('team_id', $series->team_id)
            ->where('series_id', $series->id)
            ->where('series_detached', false)
            // An occurrence in a queue slot belongs to a day that began earlier than its slot.
            ->where(fn ($query) => $query
                ->where('occurrence_at', '>', $now)
                ->when($series->uses_queue || $series->getOriginal('uses_queue'), fn ($query) => $query->orWhere('scheduled_at', '>', $now)))
            ->lockForUpdate()
            ->get();

        foreach ($posts as $post) {
            $targets = $post->targets()->get();

            // Going out or gone out: it is no longer the series' to change.
            if ($targets->contains(fn (PostTarget $target) => $target->status->isInFlight() || $target->status->isPublished())) {
                continue;
            }

            $this->toDraft->handle($series->team, $targets);

            $post->forceDelete();
            $removed++;

            DB::afterCommit(fn () => event(new PostDeleted($post->id, $post->team_id)));
        }

        return $removed;
    }
}
