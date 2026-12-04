<?php

namespace App\Jobs;

use App\Actions\Engine\DispatchDueTargets;
use App\Posts\PublishingPolicy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Claim and queue what is due for ONE channel, now instead of at the
 * dispatcher's next minute. Queued (with a delay of seconds) when a post
 * had to wait behind another post of its channel, so the wait is as long
 * as the gap and not as long as the rest of the minute.
 *
 * Like every job of the engine it is only a hint. The target's `due_at` in
 * the database is the truth: when this job is lost, `posts:dispatch` picks
 * the target up a little later, and when it runs early or twice it finds
 * nothing due and does nothing.
 */
class DispatchChannelTargetsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /**
     * @param  string|null  $platform  The channel's platform: the job goes on that platform's
     *                                 publish queue, ahead of the shared queues.
     */
    public function __construct(public string $channelId, ?string $platform = null)
    {
        $this->onQueue(PublishingPolicy::queueFor($platform));
    }

    public function handle(DispatchDueTargets $dispatch): void
    {
        $dispatch->handle(channelId: $this->channelId);
    }
}
