<?php

namespace App\Enums;

/**
 * Where a connected channel stands. Stored in `channels.status`.
 *
 * What a scheduler does with a due post for the channel:
 *   active             -> publish
 *   reconnect_required -> hold (keep it scheduled, do not fail it)
 *   paused             -> hold
 *   disconnected       -> the channel is gone; its scheduled posts become drafts
 */
enum ChannelStatus: string
{
    case Active = 'active';
    case ReconnectRequired = 'reconnect_required';
    case Paused = 'paused';
    case Disconnected = 'disconnected';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Healthy',
            self::ReconnectRequired => 'Needs reconnect',
            self::Paused => 'Paused',
            self::Disconnected => 'Disconnected',
        };
    }

    /**
     * Whether posts due for a channel in this status wait instead of going out.
     */
    public function holdsPublishing(): bool
    {
        return $this === self::ReconnectRequired || $this === self::Paused;
    }
}
