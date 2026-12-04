<?php

namespace App\Mcp\OAuth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

/**
 * `POST /oauth/register`: an MCP client introduces itself (dynamic client
 * registration, RFC 7591). The package does the registering; this adds the
 * rule of docs/API.md section 6.2 for where a client may send people back:
 * https, a loopback address, or an allowed app scheme. Plain http to any
 * other host is refused, whatever `mcp.redirect_domains` says.
 */
class RegisterClientController
{
    public function __invoke(Request $request, OAuthRegisterController $register): JsonResponse
    {
        foreach ((array) $request->input('redirect_uris', []) as $uri) {
            if (is_string($uri) && self::isPlainHttpElsewhere($uri)) {
                return response()->json([
                    'error' => 'invalid_redirect_uri',
                    'error_description' => 'Redirect addresses must use https, unless they point at this computer (localhost).',
                ], 400);
            }
        }

        $response = $register($request);

        if ($response->getStatusCode() === 201) {
            /** @var array<string, mixed> $body */
            $body = $response->getData(true);

            // The scopes this client may ask for, so it asks for more than the bare `mcp:use`.
            $response->setData([...$body, 'scope' => implode(' ', array_keys(Scopes::registered()))]);
        }

        return $response;
    }

    private static function isPlainHttpElsewhere(string $uri): bool
    {
        if (strtolower((string) parse_url($uri, PHP_URL_SCHEME)) !== 'http') {
            return false;
        }

        return ! in_array(parse_url($uri, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true);
    }
}
