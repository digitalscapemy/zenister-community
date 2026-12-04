<?php

namespace App\Enums;

/**
 * Whether an account may sign in (`users.status`).
 */
enum UserStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';

    /**
     * Get the display label for the status.
     */
    public function label(): string
    {
        return ucfirst($this->value);
    }
}
