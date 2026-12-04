<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\AdminTwoFactor;
use Closure;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Http\Request;

/**
 * Filament's panel authentication (signed in + User::canAccessPanel(), else
 * 403), with two differences:
 *
 * - signed-out visitors go straight to the app's login;
 * - a superadmin without two-factor authentication (or a passkey) is sent to
 *   the Security settings page to turn it on, instead of getting the 403.
 */
class AuthenticateAdmin extends Authenticate
{
    /**
     * Handle an incoming request.
     *
     * @param  Request  $request
     * @param  string  ...$guards
     */
    public function handle($request, Closure $next, ...$guards)
    {
        $user = $request->user();

        // A suspended account gets the 403 below, not a way in.
        if ($user instanceof User && ! $user->isSuspended() && AdminTwoFactor::blocks($user)) {
            // A Livewire or API call cannot follow a redirect to another page.
            if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
                abort(403, AdminTwoFactor::MESSAGE);
            }

            return redirect()->route('security.edit');
        }

        return parent::handle($request, $next, ...$guards);
    }

    protected function redirectTo($request): ?string
    {
        return route('login');
    }
}
