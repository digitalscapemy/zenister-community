<?php

namespace App\Jobs\Insights;

use App\Actions\Insights\SyncChannelInsights;
use App\Insights\InsightsPolicy;
use App\Models\Channel;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sync one channel's insights. Unique per channel, so the daily run and a
 * "Refresh now" never read the same channel at the same time. Never
 * retried by the queue: the sync records its own failures and the next
 * run picks the channel up again.
 */
class SyncChannelInsightsJob implements ShouldBeUnique, ShouldQueue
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
        return $this->channelId;
    }

    public function handle(SyncChannelInsights $sync): void
    {
        $channel = Channel::query()->find($this->channelId);

        if ($channel !== null) {
            $sync->handle($channel);
        }
    }
}
