<?php

namespace App\Actions\Posts;

use App\Exceptions\PlanLimitReached;
use App\Exceptions\Posts\InvalidPostState;
use App\Exceptions\Posts\NoQueueSlots;
use App\Exceptions\Posts\PostValidationFailed;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * "Add to queue": every channel of the post that has not gone out takes
 * the next free slot of its own queue (docs/ARCHITECTURE.md section 6.1).
 * The same path as scheduling, so the same validation, limits and
 * permissions apply; only the time comes from the queue.
 *
 * Slots are handed out under a lock on the channel. Should two requests
 * still pick the same slot, the unique index refuses the second one and it
 * simply looks again.
 */
class QueuePost
{
    private const ATTEMPTS = 3;

    public function __construct(private SchedulePost $schedule) {}

    /**
     * @param  string|null  $targetId  Only this target.
     *
     * @throws AuthorizationException|InvalidPostState|PostValidationFailed|PlanLimitReached|NoQueueSlots
     */
    public function handle(User $actor, Post $post, ?string $targetId = null): Post
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $post = $this->schedule->handle($actor, $post, null, null, $targetId, queue: true);

                // An occurrence of a repeating post moved by hand no longer follows its series.
                PostSeries::touchedByHand($post);

                return $post;
            } catch (UniqueConstraintViolationException $taken) {
                if ($attempt >= self::ATTEMPTS) {
                    throw new InvalidPostState('The queue changed while this post was being added. Try again.');
                }
            }
        }
    }
}
