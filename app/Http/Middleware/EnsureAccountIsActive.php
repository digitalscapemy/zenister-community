<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a suspended user out on their next request. The login form refuses
 * suspended accounts up front (FortifyServiceProvider); this covers sessions
 * that were already open and sign-ins that skip the form, such as passkeys.
 */
class EnsureAccountIsActive
{
    public const MESSAGE = 'This account has been suspended. Contact support if you think this is a mistake.';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->isSuspended()) {
            return $next($request);
        }

        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->expectsJson()) {
            abort(403, self::MESSAGE);
        }

        return redirect()->guest(route('login'))->withErrors(['email' => self::MESSAGE]);
    }
}
