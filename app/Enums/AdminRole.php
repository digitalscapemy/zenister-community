<?php

namespace App\Enums;

/**
 * Platform staff roles (`users.admin_role`). Not a workspace role: staff
 * work in /admin only.
 */
enum AdminRole: string
{
    case Superadmin = 'superadmin';
    case Support = 'support';

    /**
     * Get the display label for the role.
     */
    public function label(): string
    {
        return ucfirst($this->value);
    }
}
