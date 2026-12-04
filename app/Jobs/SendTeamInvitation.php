<?php

namespace App\Jobs;

use App\Models\TeamInvitation;
use App\Notifications\Teams\TeamInvitation as TeamInvitationNotification;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;
use LogicException;

/**
 * Emails a workspace invitation.
 *
 * Only the hash of the invitation's token is stored (App\Models\TeamInvitation),
 * so the token travels with this job, encrypted while it waits in the queue,
 * and is put on an in-memory copy of the invitation for the email.
 */
class SendTeamInvitation implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public int $invitationId, public string $plainCode) {}

    /**
     * Queue the email of an invitation that was just created.
     */
    public static function for(TeamInvitation $invitation): void
    {
        if ($invitation->plainCode === null) {
            throw new LogicException('Only an invitation that was just created can be emailed: its token is not stored.');
        }

        self::dispatch($invitation->id, $invitation->plainCode);
    }

    public function handle(): void
    {
        $invitation = TeamInvitation::query()->find($this->invitationId);

        // Cancelled, answered or run out while the email waited.
        if ($invitation === null || ! $invitation->isPending()) {
            return;
        }

        Notification::route('mail', $invitation->email)
            ->notifyNow(new TeamInvitationNotification($invitation->forMailing($this->plainCode)));
    }
}
