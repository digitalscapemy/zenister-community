<?php

namespace App\Actions\Posts;

use App\Enums\PostTargetStatus;
use App\Exceptions\Posts\InvalidPostState;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\PostTarget;
use App\Models\User;

/**
 * Move a scheduled post to another time (a drag in the calendar). A channel
 * with its own time moves by the same distance. With `$targetId`, only
 * that channel moves and from then on has its own time.
 *
 * The reservation against the monthly post limit follows the post into the
 * new month.
 */
class ReschedulePost
{
    public function __construct(private SchedulePost $schedule) {}

    public function handle(User $actor, Post $post, string $at, ?string $timezone = null, ?string $targetId = null): Post
    {
        $scheduled = $post->targets()
            ->where('status', PostTargetStatus::Scheduled->value)
            ->when($targetId !== null, fn ($query) => $query->where('id', $targetId))
            ->exists();

        $inFlight = $post->targets()->get()->contains(fn (PostTarget $target) => $target->status->isInFlight());

        if (! $scheduled && ! $inFlight) {
            throw new InvalidPostState('Only a scheduled post can be moved to another time.');
        }

        $post = $this->schedule->handle($actor, $post, $at, $timezone, $targetId);

        // An occurrence of a repeating post moved by hand no longer follows its series.
        PostSeries::touchedByHand($post);

        return $post;
    }
}
