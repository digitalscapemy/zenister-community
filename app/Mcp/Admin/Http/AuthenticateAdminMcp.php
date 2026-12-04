<?php

namespace App\Mcp\Admin\Http;

use App\Mcp\Admin\AdminMcpAccess;
use App\Mcp\Admin\AdminMcpContext;
use App\Mcp\Http\AuthenticateMcp;
use App\Mcp\OAuth\Scopes;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Guards\TokenGuard;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards `/mcp/admin`. A request gets through with an OAuth access token that:
 *
 *   - is valid and not revoked (Passport checks signature, expiry and row);
 *   - carries `admin:use` and nothing of a workspace token (`mcp:use`,
 *     `ws:{id}`), which only the admin consent screen issues;
 *   - belongs to an account that is a superadmin allowed into /admin at
 *     this very moment (AdminMcpAccess), read from the database on every
 *     request: demoting or suspending someone cuts their app off at once.
 *
 * It then binds AdminMcpContext. Anything else is a 401; the package adds
 * the `WWW-Authenticate` header pointing at this server's metadata.
 */
class AuthenticateAdminMcp
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard(AuthenticateMcp::GUARD);
        $user = $guard->user();

        if (! $user instanceof User) {
            return self::refuse('Sign in to Zenister as a superadmin to use this server.');
        }

        $token = $user->token();
        $scopes = $token instanceof AccessToken ? array_values(array_filter((array) $token->oauth_scopes, 'is_string')) : [];

        $isAdminToken = in_array(Scopes::ADMIN, $scopes, true)
            && ! in_array(Scopes::MCP, $scopes, true)
            && Scopes::workspaceId($scopes) === null
            && array_filter($scopes, Scopes::isWorkspaceScope(...)) === [];

        if (! $isAdminToken) {
            return self::refuse('This token was not issued for the Zenister admin MCP server. Connect again to the admin server.');
        }

        $fresh = $user->fresh();

        if (! $fresh instanceof User || ! AdminMcpAccess::onRequest($fresh)) {
            return self::refuse('This account may not use the Zenister admin server: it must be an active superadmin with two-factor authentication on.');
        }

        Auth::shouldUse(AuthenticateMcp::GUARD);

        $client = $guard instanceof TokenGuard ? $guard->client() : null;

        app()->scoped(AdminMcpContext::class, fn () => new AdminMcpContext(
            user: $fresh,
            scopes: $scopes,
            clientId: $client?->getKey(),
            clientName: $client?->name,
        ));

        return $next($request);
    }

    private static function refuse(string $description): JsonResponse
    {
        return response()->json(['error' => 'invalid_token', 'error_description' => $description], 401);
    }
}
