<?php

namespace App\Listeners;

use App\Actions\Admin\SignOutUser;
use App\Audit\Audit;
use App\Http\Middleware\EnsureSessionIsCurrent;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Fortify;

/**
 * Writes sign-in and account-security events to the audit log. Every
 * `handle*` method is picked up by Laravel's event discovery.
 *
 * A failed audit write is reported and swallowed here: it must never be the
 * reason somebody cannot sign in.
 */
class RecordAuthActivity
{
    public function handleLogin(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        $user = $event->user;

        // Lets "Sign out everywhere" end this session later (EnsureSessionIsCurrent).
        if (request()->hasSession()) {
            request()->session()->put(EnsureSessionIsCurrent::SESSION_KEY, $user->session_version);
        }

        rescue(fn () => Audit::record('auth.login', $user, ['remember' => $event->remember], summary: $user->email, actor: $user));
    }

    /**
     * Only the email address that was tried is kept, never the password.
     */
    public function handleFailed(Failed $event): void
    {
        $email = $event->credentials[Fortify::username()] ?? $event->credentials['email'] ?? null;
        $email = is_string($email) ? Str::limit(Str::lower(trim($email)), 255, '') : null;

        $user = $event->user instanceof User ? $event->user : null;

        rescue(fn () => Audit::system('auth.login_failed', $user, ['email' => $email], summary: $email));
    }

    public function handleLockout(Lockout $event): void
    {
        $email = $event->request->input(Fortify::username());
        $email = is_string($email) ? Str::limit(Str::lower(trim($email)), 255, '') : null;

        rescue(fn () => Audit::system('auth.lockout', null, ['email' => $email], summary: $email));
    }

    public function handlePasswordReset(PasswordReset $event): void
    {
        if ($event->user instanceof User) {
            $user = $event->user;

            // A forgotten password is often a stolen one: every session that
            // is still open on the account ends here.
            rescue(fn () => app(SignOutUser::class)->endSessions($user));

            rescue(fn () => Audit::record('auth.password.reset', $user, ['via' => 'emailed link'], summary: $user->email, actor: $user));
        }
    }

    public function handleTwoFactorConfirmed(TwoFactorAuthenticationConfirmed $event): void
    {
        $user = $event->user;

        rescue(fn () => Audit::record('auth.two_factor.enabled', $user, summary: $user->email, actor: $user));
    }

    /**
     * Also fires when someone starts turning two-factor on and backs out
     * before confirming the first code.
     */
    public function handleTwoFactorDisabled(TwoFactorAuthenticationDisabled $event): void
    {
        $user = $event->user;

        rescue(fn () => Audit::record('auth.two_factor.disabled', $user, summary: $user->email, actor: $user));
    }
}
