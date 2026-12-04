<?php

namespace App\Mcp\OAuth;

use Illuminate\Http\JsonResponse;

/**
 * The two documents an MCP client reads to find out how to sign in
 * (docs/API.md section 6.2, steps 1 and 2).
 */
class MetadataController
{
    /**
     * RFC 9728: what protects `/mcp` and which scopes exist. Asked for the
     * superadmin server (`.../oauth-protected-resource/mcp/admin`), it
     * describes that one instead, whose only scope is `admin:use`.
     */
    public function resource(?string $path = null): JsonResponse
    {
        if (trim((string) $path, '/') === 'mcp/admin') {
            return response()->json([
                'resource' => route('mcp.admin'),
                'authorization_servers' => [self::issuer()],
                'scopes_supported' => [Scopes::ADMIN],
                'bearer_methods_supported' => ['header'],
                'resource_name' => config('app.name').' admin',
            ]);
        }

        return response()->json([
            'resource' => route('mcp'),
            'authorization_servers' => [self::issuer()],
            'scopes_supported' => array_keys(Scopes::registered()),
            'bearer_methods_supported' => ['header'],
            'resource_name' => config('app.name'),
        ]);
    }

    /**
     * RFC 8414: where to register, authorize and get tokens.
     */
    public function server(): JsonResponse
    {
        return response()->json([
            'issuer' => self::issuer(),
            'authorization_endpoint' => route('passport.authorizations.authorize'),
            'token_endpoint' => route('passport.token'),
            'registration_endpoint' => route('mcp.oauth.register'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => array_keys(Scopes::passport()),
        ]);
    }

    private static function issuer(): string
    {
        $issuer = config('mcp.authorization_server');

        return is_string($issuer) && $issuer !== '' ? $issuer : url('/');
    }
}
