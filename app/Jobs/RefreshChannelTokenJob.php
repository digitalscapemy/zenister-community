<?php

namespace App\Jobs;

use App\Actions\Engine\RefreshChannelToken;
use App\Models\Channel;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Refresh one channel's token ahead of its expiry. Queued by
 * `channels:refresh-tokens`; all the rules live in RefreshChannelToken.
 */
class RefreshChannelTokenJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Seconds the uniqueness lock is kept if the job never runs. */
    public int $uniqueFor = 300;

    public function __construct(public string $channelId) {}

    public function uniqueId(): string
    {
        return $this->channelId;
    }

    public function handle(RefreshChannelToken $refresh): void
    {
        $channel = Channel::query()->find($this->channelId);

        if ($channel !== null) {
            $refresh->handle($channel);
        }
    }
}
