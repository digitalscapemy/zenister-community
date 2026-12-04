<?php

namespace App\Inbox;

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\TeamPermission;
use App\Models\User;
use Throwable;

/**
 * The number on the Inbox item of the navigation rail: the open
 * conversations of the current workspace that hold something unread
 * (the product spec section 2.1).
 *
 * Shared with every page as the Inertia prop `inboxUnread`, so it is fresh
 * after every navigation; the Inbox screen keeps it up to date in between
 * from its own polling. Null when there is nothing to show a badge for: no
 * workspace, a role that cannot see the inbox, or a plan without it.
 */
final class InboxBadge
{
    public function __construct(private Entitlements $entitlements) {}

    public function for(?User $user): ?int
    {
        $team = $user?->currentTeam;

        if ($user === null || $team === null) {
            return null;
        }

        try {
            if (! $user->hasTeamPermission($team, TeamPermission::ViewInbox) || ! $this->entitlements->for($team)->allows(Feature::Inbox)) {
                return null;
            }

            return ThreadQueries::unreadCount($team->id);
        } catch (Throwable $e) {
            // A badge must never take a page down with it.
            report($e);

            return null;
        }
    }
}
