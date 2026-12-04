<?php

namespace App\Enums;

/**
 * Whether an outbound webhook endpoint receives events. See docs/API.md
 * section 4.14.
 */
enum WebhookEndpointStatus: string
{
    case Enabled = 'enabled';
    /** Switched off by a member. */
    case Paused = 'paused';
    /** Switched off by Zenister after it kept failing (docs/API.md section 5.5). */
    case Disabled = 'disabled';

    public function label(): string
    {
        return match ($this) {
            self::Enabled => 'Enabled',
            self::Paused => 'Paused',
            self::Disabled => 'Disabled',
        };
    }
}
