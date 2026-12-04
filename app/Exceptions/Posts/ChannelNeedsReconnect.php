<?php

namespace App\Exceptions\Posts;

/**
 * A retry was asked for a channel that still has to be reconnected (409).
 */
class ChannelNeedsReconnect extends PostException
{
    public function __construct(public readonly string $channelId, string $channelName)
    {
        parent::__construct("{$channelName} needs to be reconnected before we can post to it.");
    }

    public function errorCode(): string
    {
        return 'channel_reconnect_required';
    }

    public function context(): array
    {
        return ['channel_id' => $this->channelId];
    }
}
