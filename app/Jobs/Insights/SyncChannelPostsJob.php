<?php

namespace App\Jobs\Insights;

use App\Actions\Insights\SyncChannelPosts;
use App\Insights\InsightsPolicy;
use App\Models\Channel;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One run of the full post history sync of a channel: as much as fits in
 * `insights.history.budget_seconds`. Unique per channel and never retried
 * by the queue; `insights:posts` queues the next run.
 */
class SyncChannelPostsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Below the queue's retry_after (90), so a slow job is not handed out twice. */
    public int $timeout = 80;

    public int $uniqueFor = 600;

    public function __construct(public string $channelId)
    {
        $this->onQueue(InsightsPolicy::queue());
    }

    public function uniqueId(): string
    {
        return 'posts:'.$this->channelId;
    }

    public function handle(SyncChannelPosts $sync): void
    {
        $channel = Channel::query()->withoutGlobalScopes()->find($this->channelId);

        if ($channel !== null) {
            $sync->handle($channel);
        }
    }
}
