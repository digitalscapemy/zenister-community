<?php

namespace App\Mcp\Admin;

use App\Models\User;
use Laravel\Fortify\Features;

/**
 * Whether an account may use the superadmin MCP server right now.
 *
 * At the consent screen the rule is exactly the /admin rule,
 * `User::canAccessAdmin()`: a superadmin, not suspended, signed in with
 * two-factor or a passkey.
 *
 * On every MCP request after that it is the same rule, read fresh from the
 * database, so removing superadmin or suspending the account cuts the app
 * off at its very next call. A request carries no session, so "signed in
 * with a passkey" cannot be seen there: an account that has a passkey
 * counts, as the passkey sign-in was already checked at consent.
 */
final class AdminMcpAccess
{
    public static function atConsent(User $user): bool
    {
        return $user->canAccessAdmin();
    }

    public static function onRequest(User $user): bool
    {
        if ($user->canAccessAdmin()) {
            return true;
        }

        return $user->isSuperadmin()
            && ! $user->isSuspended()
            && Features::enabled(Features::passkeys())
            && $user->passkeys()->exists();
    }
}
