<?php

use App\Api\Problems\ProblemFactory;
use App\Http\Middleware\ApplySystemSettings;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureSessionIsCurrent;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ProtectAuthForms;
use App\Http\Middleware\RequirePasswordWhenSet;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ServeMarkdownToAgents;
use App\Http\Middleware\SetTeamUrlDefaults;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // The public API (docs/API.md): key authentication, no session.
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::group([], base_path('routes/webhooks.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Fortify and passkey routes ask for `password.confirm`; accounts without a password pass.
        $middleware->alias(['password.confirm' => RequirePasswordWhenSet::class]);

        // Every request, /admin and webhooks included: picks up settings an
        // admin saved in another process since this one booted.
        $middleware->append(ApplySystemSettings::class);

        // Every response: nosniff, referrer policy, no framing, HSTS, and the
        // Content-Security-Policy of the app's pages (config/security.php).
        $middleware->append(SecurityHeaders::class);

        $middleware->web(append: [
            EnsureAccountIsActive::class,
            EnsureSessionIsCurrent::class,
            // Rate limits and Turnstile for register, forgot and reset password, confirm password.
            ProtectAuthForms::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            SetTeamUrlDefaults::class,
            // Public pages as Markdown for agents that send Accept: text/markdown.
            ServeMarkdownToAgents::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Errors go to Sentry when it is switched on in /admin (it does nothing without a DSN).
        Integration::handles($exceptions);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // The public API answers every error as problem+json, also the ones
        // raised before a route is reached (a wrong method, for one).
        $exceptions->render(fn (Throwable $e, Request $request) => $request->is('api/v1', 'api/v1/*')
            ? ProblemFactory::fromThrowable($e, $request)
            : null);
    })->create();
