<?php

namespace App\Observers;

use App\Actions\Engine\ReturnTargetsToDraft;
use App\Actions\Engine\TargetHolds;
use App\Enums\ChannelStatus;
use App\Models\Channel;

/**
 * Keeps scheduled posts in step with their channel, wherever the channel's
 * status is changed (reconnect, pause and resume, health check, token
 * refresh, disconnect):
 *
 *   needs reconnect / paused  -> its scheduled posts are held
 *   active again              -> held posts are released and go out
 *   disconnected              -> its scheduled posts become drafts
 */
class ChannelObserver
{
    public function __construct(
        private TargetHolds $holds,
        private ReturnTargetsToDraft $toDraft,
    ) {}

    public function updated(Channel $channel): void
    {
        if (! $channel->wasChanged('status') && ! $channel->wasChanged('disconnected_at')) {
            return;
        }

        if ($channel->disconnected_at !== null || $channel->status === ChannelStatus::Disconnected) {
            $this->toDraft->forChannel($channel);

            return;
        }

        if ($channel->status === ChannelStatus::Active) {
            $this->holds->releaseForChannel($channel);

            return;
        }

        $this->holds->holdForChannel($channel);
    }
}
