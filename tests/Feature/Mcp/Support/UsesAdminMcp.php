<?php

namespace Tests\Feature\Mcp\Support;

use App\Mcp\Admin\AdminMcpContext;
use App\Mcp\Admin\ZenisterAdminServer;
use App\Mcp\OAuth\Scopes;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse as HttpResponse;
use Laravel\Mcp\Server\Testing\TestResponse as ToolResponse;

/**
 * Shared setup for the admin MCP server tests, next to UsesMcp:
 *   - `actingAsAdminMcp()` + `adminTool()`: a tool called directly;
 *   - `connectAdmin()` + `adminCall()`: a real token from the admin consent
 *     screen, sent to `/mcp/admin` over HTTP.
 */
trait UsesAdminMcp
{
    use UsesMcp;

    public function actingAsAdminMcp(User $user): void
    {
        app()->instance(AdminMcpContext::class, new AdminMcpContext($user, [Scopes::ADMIN], 'test-client', 'Test client'));
        Auth::setUser($user);
    }

    /**
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     */
    public function adminTool(string $tool, array $arguments = []): ToolResponse
    {
        return ZenisterAdminServer::tool($tool, $arguments);
    }

    /**
     * The consent screen for the admin server, as a client opens it.
     *
     * @param  array<string, string>  $query
     */
    public function adminAuthorizeUrl(string $clientId, string $verifier, array $query = []): string
    {
        return '/oauth/authorize?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => 'http://localhost:33418/callback',
            'response_type' => 'code',
            'scope' => Scopes::ADMIN,
            'resource' => url('/mcp/admin'),
            'state' => 'state-123',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            ...$query,
        ]);
    }

    /**
     * The whole OAuth flow for the admin server: authorize, admin consent, code for tokens.
     *
     * @param  array<string, string>  $query
     * @return array{access_token: string, refresh_token: string, client_id: string}
     */
    public function connectAdmin(User $user, array $query = []): array
    {
        $this->useTestKeys();
        $this->withoutVite();

        $clientId = $this->registerClient('Claude');
        $verifier = Str::random(64);

        $this->actingAs($user);

        $consent = $this->get($this->adminAuthorizeUrl($clientId, $verifier, $query))->assertOk();

        $approved = $this->post('/oauth/authorize', [
            'auth_token' => $consent->inertiaProps('authToken'),
            'mode' => 'admin',
        ])->assertRedirect();

        parse_str((string) parse_url((string) $approved->headers->get('Location'), PHP_URL_QUERY), $params);

        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => 'http://localhost:33418/callback',
            'code' => $params['code'] ?? '',
            'code_verifier' => $verifier,
        ])->assertOk();

        return [
            'access_token' => (string) $tokens->json('access_token'),
            'refresh_token' => (string) $tokens->json('refresh_token'),
            'client_id' => $clientId,
        ];
    }

    /**
     * One JSON-RPC request to `/mcp/admin`.
     *
     * @param  array<string, mixed>  $params
     */
    public function adminRpc(?string $token, string $method, array $params = []): HttpResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/mcp/admin', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], array_filter([
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => $token === null ? null : "Bearer {$token}",
        ]));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function adminCall(string $token, string $name, array $arguments = []): HttpResponse
    {
        return $this->adminRpc($token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
    }
}
