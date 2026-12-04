<?php

namespace App\Listeners;

use App\Http\Controllers\Auth\SocialAuthController;
use App\Models\User;
use Illuminate\Auth\Events\Login;

/**
 * Finishes a Google/GitHub link that was waiting for the owner of the
 * account to log in (SocialAuthController::callback): the provider account
 * is only attached once that user is fully signed in, two-factor included,
 * in the same browser session and within a few minutes.
 */
class CompletePendingSocialLink
{
    public function handle(Login $event): void
    {
        if (! $event->user instanceof User || ! request()->hasSession()) {
            return;
        }

        $pending = request()->session()->pull(SocialAuthController::PENDING_LINK);

        if (! is_array($pending)
            || ($pending['user_id'] ?? null) !== $event->user->id
            || (int) ($pending['expires_at'] ?? 0) < now()->getTimestamp()) {
            return;
        }

        // Never let a failed link (the provider account got taken meanwhile) block the sign-in.
        rescue(fn () => SocialAuthController::attach($event->user, $pending));
    }
}
