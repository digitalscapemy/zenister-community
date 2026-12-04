<?php

namespace App\Jobs;

use App\Actions\Channels\CheckChannelHealth;
use App\Models\Channel;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Check one channel against its platform. Queued by `channels:check-health`.
 */
class CheckChannelHealthJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 300;

    public function __construct(public string $channelId) {}

    public function uniqueId(): string
    {
        return $this->channelId;
    }

    public function handle(CheckChannelHealth $check): void
    {
        $channel = Channel::query()->find($this->channelId);

        if ($channel !== null) {
            $check->handle($channel);
        }
    }
}
