<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends a session that was started before the account was signed out
 * everywhere.
 *
 * Signing in stores the account's `session_version` in the session
 * (RecordAuthActivity); "Sign out everywhere" raises the number on the
 * account. Unlike deleting session rows, this works with every session
 * driver, Redis included.
 */
class EnsureSessionIsCurrent
{
    public const SESSION_KEY = 'auth.session_version';

    public const MESSAGE = 'You were signed out. Please log in again.';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $request->hasSession()) {
            return $next($request);
        }

        // Sessions from before this check existed carry no number: they count as 0.
        if ((int) $request->session()->get(self::SESSION_KEY, 0) === (int) $user->session_version) {
            return $next($request);
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
            abort(401, self::MESSAGE);
        }

        return redirect()->guest(route('login'))->with('status', self::MESSAGE);
    }
}
