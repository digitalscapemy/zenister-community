<?php

namespace App\Support;

use App\Models\User;
use Laravel\Fortify\Features;

/**
 * The rule that /admin only opens for a superadmin who has confirmed
 * two-factor authentication, or who signed in with a passkey.
 */
final class AdminTwoFactor
{
    public const MESSAGE = 'Turn on two-factor authentication, or sign in with a passkey, to open the admin panel.';

    /** Session: this sign-in was made with a passkey (set by PasskeyLoginResponse). */
    public const PASSKEY_SESSION = 'auth.signed_in_with_passkey';

    /**
     * Whether the rule is enforced. It always is, except on a developer
     * machine that asked for it to be off: APP_ENV=local together with
     * ADMIN_REQUIRE_2FA=false. Neither alone is enough.
     */
    public static function required(): bool
    {
        return ! (app()->environment('local') && config('admin.require_two_factor') === false);
    }

    /**
     * Whether this sign-in went through more than a password.
     *
     * With two-factor authentication on, every way of signing in asks for
     * the code. A passkey only counts when it was the passkey that signed
     * the user in: an account that merely has one can still be entered
     * with its password alone, and that must not open /admin.
     */
    public static function satisfiedBy(User $user): bool
    {
        if (Features::enabled(Features::twoFactorAuthentication()) && $user->hasEnabledTwoFactorAuthentication()) {
            return true;
        }

        return Features::enabled(Features::passkeys())
            && self::signedInWithPasskey()
            && $user->passkeys()->exists();
    }

    private static function signedInWithPasskey(): bool
    {
        $request = request();

        return $request->hasSession() && $request->session()->get(self::PASSKEY_SESSION) === true;
    }

    /**
     * Whether the user is a superadmin who is kept out of /admin by the rule.
     */
    public static function blocks(User $user): bool
    {
        return $user->isSuperadmin() && self::required() && ! self::satisfiedBy($user);
    }
}
