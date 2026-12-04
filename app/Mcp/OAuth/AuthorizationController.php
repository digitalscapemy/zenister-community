<?php

namespace App\Mcp\OAuth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Laravel\Passport\Client;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Http\Controllers\AuthorizationController as PassportAuthorizationController;
use Laravel\Passport\Scope;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /oauth/authorize`: where an MCP client sends the person to connect.
 * Passport checks the request and signs the person in if needed; two things
 * differ from its defaults:
 *
 *   - PKCE with S256 is required (docs/API.md section 6.2);
 *   - the consent screen is always shown, also to someone who connected the
 *     same app before, because a workspace has to be picked every time.
 */
class AuthorizationController extends PassportAuthorizationController
{
    public function authorize(
        ServerRequestInterface $psrRequest,
        Request $request,
        ResponseInterface $psrResponse,
        AuthorizationViewResponse $viewResponse,
    ): Response|AuthorizationViewResponse {
        if ($request->query('code_challenge_method') !== 'S256' || ! is_string($request->query('code_challenge'))) {
            return response()->json([
                'error' => 'invalid_request',
                'error_description' => 'PKCE is required: send code_challenge with code_challenge_method=S256.',
            ], 400);
        }

        return parent::authorize($psrRequest, $request, $psrResponse, $viewResponse);
    }

    /**
     * Never approve silently.
     *
     * @param  Scope[]  $scopes
     */
    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        return false;
    }
}
