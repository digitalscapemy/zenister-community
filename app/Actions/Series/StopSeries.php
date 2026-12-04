<?php

namespace App\Actions\Series;

use App\Actions\Posts\DeletePost;
use App\Audit\Audit;
use App\Enums\PostStatus;
use App\Exceptions\Posts\InvalidPostState;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\User;
use App\Posts\PostAccess;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Stop a repeating post for good. Its future occurrences that have not
 * been published are deleted (and give their place in the monthly post
 * limit back); what went out, or is going out right now, stays.
 *
 * Final: a stopped series does not start again.
 */
class StopSeries
{
    public function __construct(private DeletePost $delete) {}

    /**
     * @throws AuthorizationException
     */
    public function handle(User $actor, PostSeries $series): PostSeries
    {
        $team = $series->team;
        $access = PostAccess::for($actor, $team);
        $access->authorize($access->canPublish());

        return DB::transaction(function () use ($actor, $series, $team) {
            $series = PostSeries::query()->where('team_id', $team->id)->lockForUpdate()->findOrFail($series->id);

            $series->status = PostSeries::ENDED;
            $series->save();

            $removed = 0;

            $posts = Post::query()
                ->where('team_id', $team->id)
                ->where('series_id', $series->id)
                // An occurrence in a queue slot belongs to a day that began earlier than its slot.
                ->where(fn ($query) => $query
                    ->where('occurrence_at', '>', CarbonImmutable::now())
                    ->when($series->uses_queue, fn ($query) => $query->orWhere(fn ($queued) => $queued
                        ->where('series_detached', false)
                        ->where('scheduled_at', '>', CarbonImmutable::now()))))
                ->whereIn('status', [PostStatus::Draft->value, PostStatus::Scheduled->value])
                ->get();

            foreach ($posts as $post) {
                try {
                    $this->delete->handle($actor, $post);
                    $removed++;
                } catch (InvalidPostState|AuthorizationException) {
                    // Being published this very moment, or not this person's to delete: it stays.
                }
            }

            Audit::record('series.stopped', $series, ['occurrences_removed' => $removed], $team, actor: $actor);

            return $series->refresh();
        });
    }
}
