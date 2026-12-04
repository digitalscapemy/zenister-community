<?php

namespace App\Http\Middleware;

use App\Support\Turnstile;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rate limits and the Turnstile check for the account forms whose routes
 * belong to Fortify (they cannot be given middleware where they are
 * defined). Login, the two-factor challenge and passkeys have Fortify's own
 * limiters (FortifyServiceProvider).
 *
 * Per route name: how many posts per minute and per hour one key may make,
 * what the key is, and whether Turnstile is asked for when it is on.
 */
class ProtectAuthForms
{
    /**
     * @var array<string, array{per_minute: int, per_hour: int, by: 'ip'|'user', turnstile: bool, field: string}>
     */
    private const FORMS = [
        // Opening accounts: the form bots fill in.
        'register.store' => ['per_minute' => 6, 'per_hour' => 30, 'by' => 'ip', 'turnstile' => true, 'field' => 'email'],
        // Sends email to an address the visitor names. (The password broker
        // also allows one link per address per minute, config/auth.php.)
        'password.email' => ['per_minute' => 6, 'per_hour' => 30, 'by' => 'ip', 'turnstile' => true, 'field' => 'email'],
        // Guessing a reset token.
        'password.update' => ['per_minute' => 6, 'per_hour' => 30, 'by' => 'ip', 'turnstile' => false, 'field' => 'email'],
        // Guessing the password from inside a session somebody left open.
        'password.confirm.store' => ['per_minute' => 6, 'per_hour' => 30, 'by' => 'user', 'turnstile' => false, 'field' => 'password'],
    ];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $form = self::FORMS[(string) $request->route()?->getName()] ?? null;

        if ($form === null || ! $request->isMethod('POST')) {
            return $next($request);
        }

        $name = (string) $request->route()?->getName();
        $who = $form['by'] === 'user' ? 'user:'.($request->user()?->getAuthIdentifier() ?? $request->ip()) : 'ip:'.$request->ip();

        foreach (['per_minute' => 60, 'per_hour' => 3600] as $limit => $seconds) {
            $key = "auth-form:{$name}:{$limit}:{$who}";

            if (RateLimiter::tooManyAttempts($key, $form[$limit])) {
                throw ValidationException::withMessages([
                    $form['field'] => __('Too many attempts. Please try again in :seconds seconds.', ['seconds' => RateLimiter::availableIn($key)]),
                ])->status(Response::HTTP_TOO_MANY_REQUESTS);
            }

            RateLimiter::hit($key, $seconds);
        }

        if ($form['turnstile'] && Turnstile::enabled() && ! Turnstile::passes($request->input(Turnstile::FIELD), $request->ip())) {
            throw ValidationException::withMessages([
                $form['field'] => __('We could not confirm that you are not a robot. Please try again.'),
            ]);
        }

        return $next($request);
    }
}
