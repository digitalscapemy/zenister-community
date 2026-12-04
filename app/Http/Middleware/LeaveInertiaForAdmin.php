<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin panel is not an Inertia page. When the product UI lands on it
 * through an Inertia visit (for example the redirect after login), tell
 * Inertia to do a full page load instead of showing the HTML in a modal.
 */
class LeaveInertiaForAdmin
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && $request->header('X-Inertia') && ! $request->header('X-Livewire')) {
            return Inertia::location($request->fullUrl());
        }

        return $next($request);
    }
}
