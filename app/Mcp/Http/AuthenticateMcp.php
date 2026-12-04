<?php

namespace App\Mcp\Http;

use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Models\Team;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Guards\TokenGuard;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards `/mcp`. A request gets through with an OAuth access token that:
 *
 *   - is valid and not revoked (Passport checks the signature, the expiry
 *     and the token's row, so revoking a connected app counts at once);
 *   - carries `mcp:use` and exactly one workspace (`ws:{id}`);
 *   - belongs to an active account that is still a member of that workspace.
 *
 * It then binds McpContext, and makes that workspace the user's current one
 * for this request only (nothing is saved), so code that asks "the current
 * workspace" can never land in another one.
 *
 * Anything else is a 401: the package adds the `WWW-Authenticate` header
 * that tells the client where to start the OAuth flow.
 */
class AuthenticateMcp
{
    public const GUARD = 'oauth';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard(self::GUARD);
        $user = $guard->user();

        if (! $user instanceof User) {
            return self::refuse('invalid_token', 'Sign in to Zenister to use this server.');
        }

        if ($user->isSuspended()) {
            return self::refuse('invalid_token', 'This account has been suspended.');
        }

        $token = $user->token();
        $scopes = $token instanceof AccessToken ? array_values(array_filter((array) $token->oauth_scopes, 'is_string')) : [];
        $teamId = Scopes::workspaceId($scopes);

        if (! in_array(Scopes::MCP, $scopes, true) || $teamId === null) {
            return self::refuse('invalid_token', 'This token was not issued for the Zenister MCP server. Connect again.');
        }

        $team = $user->teams()->where('teams.id', $teamId)->first();

        if (! $team instanceof Team) {
            return self::refuse('invalid_token', 'You are no longer a member of the workspace this connection was made for. Connect again and choose a workspace.');
        }

        Auth::shouldUse(self::GUARD);
        $user->setRelation('currentTeam', $team);

        $client = $guard instanceof TokenGuard ? $guard->client() : null;

        app()->scoped(McpContext::class, fn () => new McpContext(
            user: $user,
            team: $team,
            scopes: $scopes,
            clientId: $client?->getKey(),
            clientName: $client?->name,
        ));

        return $next($request);
    }

    private static function refuse(string $error, string $description): JsonResponse
    {
        return response()->json(['error' => $error, 'error_description' => $description], 401);
    }
}
