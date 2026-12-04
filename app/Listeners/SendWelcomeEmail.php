<?php

namespace App\Listeners;

use App\Mail\WelcomeMail;
use App\Models\User;
use App\Onboarding\Onboarding;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Mail;

/**
 * Sends the welcome email once the address is known to be real. Both
 * `handle*` methods are picked up by Laravel's event discovery.
 *
 * A failure here is reported and swallowed: it must never be the reason
 * somebody cannot verify their address or sign up.
 */
class SendWelcomeEmail
{
    public function __construct(private Onboarding $onboarding) {}

    /**
     * The person clicked the link in the verification email.
     */
    public function handleVerified(Verified $event): void
    {
        if ($event->user instanceof User) {
            $this->welcome($event->user);
        }
    }

    /**
     * Sign-up with Google or GitHub: the address arrives verified, so no
     * Verified event follows.
     */
    public function handleRegistered(Registered $event): void
    {
        if ($event->user instanceof User && $event->user->hasVerifiedEmail()) {
            $this->welcome($event->user);
        }
    }

    private function welcome(User $user): void
    {
        rescue(function () use ($user): void {
            $record = $this->onboarding->record($user);

            if ($record->welcomed_at !== null) {
                return;
            }

            // Marked first, so a second event cannot send a second email.
            $record->update(['welcomed_at' => now()]);

            Mail::to($user->email)->send(new WelcomeMail($user));
        });
    }
}
