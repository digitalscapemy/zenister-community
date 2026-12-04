<?php

namespace App\Http\Middleware;

use App\Settings\SystemSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks up settings an admin saved in another process since this one last
 * applied them (one cache read per request; see SystemSettings).
 *
 * With one framework boot per request this only matters for a save that
 * lands between boot and here. It is what makes a long-lived process, such
 * as an Octane worker, safe to run.
 */
class ApplySystemSettings
{
    public function __construct(private SystemSettings $settings) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->settings->refreshIfStale();

        return $next($request);
    }
}
