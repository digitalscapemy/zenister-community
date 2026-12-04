<?php

namespace App\Jobs;

use App\Actions\Engine\PublishTarget;
use App\Posts\PublishingPolicy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Publish one claimed target. Queued by `posts:dispatch`; all the rules
 * live in PublishTarget.
 *
 * The queue is only a hint that work is waiting. The truth is the target's
 * row: a job that is lost is made up for when its lease runs out, and a job
 * that arrives late (its lease token is no longer the current one) does
 * nothing. So the job is never retried by the queue itself.
 */
class PublishTargetJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Below the queue's retry_after (90), so a slow job is not handed out twice. */
    public int $timeout = 80;

    /**
     * @param  string|null  $platform  Picks the platform's own queue (PublishingPolicy::queueFor).
     */
    public function __construct(public string $targetId, public string $leaseToken, ?string $platform = null)
    {
        $this->onQueue(PublishingPolicy::queueFor($platform));
    }

    public function handle(PublishTarget $publish): void
    {
        $publish->handle($this->targetId, $this->leaseToken);
    }
}
