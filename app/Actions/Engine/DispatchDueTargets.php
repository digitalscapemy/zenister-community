<?php

namespace App\Actions\Engine;

use App\Jobs\PublishTargetJob;

/**
 * Claims what is due and queues one publish job per target, until nothing
 * is left (a backlog is cleared in one run). See docs/ARCHITECTURE.md
 * section 5.1.
 *
 * Runs every minute from `posts:dispatch`, and right after "Publish now"
 * or "Retry" for that one post so the person does not wait for the minute.
 */
class DispatchDueTargets
{
    /** Stops a run that would never end if claims kept coming back. */
    private const MAX_ROUNDS = 50;

    public function __construct(private ClaimDueTargets $claim) {}

    /**
     * @param  string|null  $postId  Only this post's targets.
     * @param  string|null  $channelId  Only this channel's targets.
     * @return int How many targets were handed to the queue.
     */
    public function handle(?string $postId = null, ?string $channelId = null): int
    {
        $dispatched = 0;

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $claimed = $this->claim->handle(postId: $postId, channelId: $channelId);

            if ($claimed === []) {
                break;
            }

            foreach ($claimed as $claim) {
                PublishTargetJob::dispatch($claim['id'], $claim['lease_token'], $claim['platform']);
                $dispatched++;
            }
        }

        return $dispatched;
    }
}
