<?php

namespace App\Flows;

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Flows\Contracts\InboxGateway;
use App\Models\Team;

/**
 * Whether a workspace's flows may use the Inbox: the keyword trigger, and
 * the actions that reply to a comment or send a direct message.
 *
 * Two things must hold: this build has an Inbox at all (InboxGateway), and
 * the workspace's plan includes it (`Feature::Inbox`). Everything in Flows
 * that touches the Inbox asks here: switching a flow on, saving one that is
 * on, setting one off, and carrying out its actions.
 */
final class InboxAccess
{
    public function __construct(private InboxGateway $inbox, private Entitlements $entitlements) {}

    public function allowed(Team $team): bool
    {
        return $this->refusal($team) === null;
    }

    /**
     * Null when the workspace's flows may use the Inbox, else why not, in
     * a sentence for a member.
     */
    public function refusal(Team $team): ?string
    {
        if (! $this->inbox->available()) {
            return 'This needs the Inbox, which is not available yet.';
        }

        if (! $this->entitlements->for($team)->allows(Feature::Inbox)) {
            return 'This needs the Inbox, which is not part of the plan of this workspace. Upgrade the plan to use it.';
        }

        return null;
    }
}
