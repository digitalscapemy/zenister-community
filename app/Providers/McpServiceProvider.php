<?php

namespace App\Providers;

use App\Api\RateTier;
use App\Mcp\Http\AuthenticateMcp;
use App\Mcp\McpContext;
use App\Mcp\OAuth\AuthorizationController;
use App\Mcp\OAuth\ConsentScreen;
use App\Mcp\OAuth\PassportKeys;
use App\Mcp\OAuth\ScopeRepository;
use App\Mcp\OAuth\Scopes;
use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge\ScopeRepository as PassportScopeRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;

/**
 * The MCP server and the OAuth 2.1 server (Passport) in front of it. See
 * docs/API.md section 6. Routes: routes/ai.php. Code: app/Mcp.
 *
 * Passport is only used for OAuth here. People still sign in to the app
 * with Fortify; the `oauth` guard is used by `/mcp` alone.
 */
class McpServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // routes/ai.php registers the few OAuth routes that are needed, with our own consent step.
        Passport::ignoreRoutes();

        $this->app->bind(PassportScopeRepository::class, ScopeRepository::class);

        $this->app->when(AuthorizationController::class)
            ->needs(StatefulGuard::class)
            ->give(fn () => Auth::guard(config('passport.guard')));

        // The signing keys are made the first time something needs them.
        $this->app->beforeResolving(AuthorizationServer::class, fn () => PassportKeys::ensure());
        $this->app->beforeResolving(ResourceServer::class, fn () => PassportKeys::ensure());
    }

    public function boot(): void
    {
        Passport::tokensCan(Scopes::passport());
        Passport::tokensExpireIn(CarbonInterval::minutes(max(1, (int) config('mcp.access_token_minutes', 60))));
        Passport::refreshTokensExpireIn(CarbonInterval::days(max(1, (int) config('mcp.refresh_token_days', 30))));

        // Agents connect through a browser; there is no device flow.
        Passport::$deviceCodeGrantEnabled = false;

        // File modes cannot be set on a folder mounted from Windows, which is how the app runs in development.
        Passport::$validateKeyPermissions = ! $this->app->environment('local', 'testing');

        Passport::authorizationView(
            fn (array $parameters) => $this->app->make(ConsentScreen::class)->render($parameters)->toResponse($parameters['request']),
        );

        RateLimiter::for('mcp', function (Request $request) {
            // Runs after AuthenticateMcp, so the workspace is known: the limit
            // is the workspace's tier (App\Api\RateTier), shared by everyone
            // connected to it, unless MCP_RATE_LIMIT sets one number for all.
            $team = app()->bound(McpContext::class) ? app(McpContext::class)->team : null;
            $configured = config('mcp.rate_limit_per_minute');

            $limit = $configured !== null ? (int) $configured : ($team === null ? 60 : RateTier::perMinute($team));
            $user = Auth::guard(AuthenticateMcp::GUARD)->user();

            return Limit::perMinute(max(1, $limit))
                ->by($team !== null ? 'team:'.$team->id : ($user === null ? 'ip:'.$request->ip() : 'user:'.$user->getAuthIdentifier()));
        });
    }
}
