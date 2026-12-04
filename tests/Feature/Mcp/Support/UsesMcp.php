<?php

namespace Tests\Feature\Mcp\Support;

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Mcp\McpContext;
use App\Mcp\OAuth\PassportKeys;
use App\Mcp\OAuth\Scopes;
use App\Mcp\ZenisterServer;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse as HttpResponse;
use Laravel\Mcp\Server\Testing\TestResponse as ToolResponse;
use Laravel\Passport\Passport;
use Tests\Feature\Posts\Support\BuildsPosts;

/**
 * Shared setup for the MCP tests.
 *
 * Two ways to reach a tool:
 *   - `actingThroughMcp()` + `tool()`: the tool is called directly, as the
 *     middleware would have set things up. Fast; used for what tools do.
 *   - `connect()` + `callTool()`: a real token from the real OAuth flow,
 *     sent to `/mcp` over HTTP. Used for everything about access.
 */
trait UsesMcp
{
    use BuildsPosts;

    /**
     * A member of a workspace whose plan includes MCP.
     *
     * @return array{0: User, 1: Team}
     */
    public function mcpWorkspace(TeamRole $role = TeamRole::Owner): array
    {
        [$user, $team] = $this->workspace($role);
        $this->allowMcp($team);

        return [$user, $team];
    }

    /**
     * Give a workspace MCP access and room for API calls and posts.
     */
    public function allowMcp(Team $team): void
    {
        $team->forceFill(['limit_overrides' => [
            ...($team->limit_overrides ?? []),
            Feature::Mcp->value => ['value' => true],
            Limit::ApiCallsMonthly->value => ['value' => null],
            Limit::PostsMonthly->value => ['value' => null],
        ]])->save();

        app(Entitlements::class)->flush();
    }

    /**
     * Sign keys for the test run, kept out of `storage/`.
     */
    public function useTestKeys(): void
    {
        Passport::loadKeysFrom(sys_get_temp_dir().DIRECTORY_SEPARATOR.'zenister-test-oauth-keys');
        PassportKeys::ensure(2048);
    }

    /**
     * Act as a member through MCP, as if their token carried these scopes.
     *
     * @param  list<string>|null  $scopes  Default: everything that can be granted.
     */
    public function actingThroughMcp(User $user, Team $team, ?array $scopes = null): void
    {
        app()->instance(McpContext::class, new McpContext($user, $team, $scopes ?? Scopes::grantableIds()));
    }

    /**
     * Call a tool directly.
     *
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     */
    public function tool(string $tool, array $arguments = []): ToolResponse
    {
        app()->forgetScopedInstances();

        return ZenisterServer::tool($tool, $arguments);
    }

    /**
     * Register a client the way an MCP client does and return its ID.
     */
    public function registerClient(string $name = 'Claude', string $redirect = 'http://localhost:33418/callback'): string
    {
        return (string) $this->postJson('/oauth/register', ['client_name' => $name, 'redirect_uris' => [$redirect]])
            ->assertCreated()
            ->json('client_id');
    }

    /**
     * The whole OAuth flow for a signed-in member: authorize, consent
     * (workspace + scopes), code for tokens.
     *
     * @param  list<string>|null  $scopes  What the person ticks. Default: everything offered.
     * @return array{access_token: string, refresh_token: string, client_id: string}
     */
    public function connect(User $user, Team $team, ?array $scopes = null, ?string $clientId = null): array
    {
        $this->useTestKeys();

        // The consent page may be newer than the built assets.
        $this->withoutVite();

        $clientId ??= $this->registerClient();
        $redirect = 'http://localhost:33418/callback';
        $verifier = Str::random(64);

        $this->actingAs($user);

        $consent = $this->get('/oauth/authorize?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'state-123',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]))->assertOk();

        $approved = $this->post('/oauth/authorize', [
            'auth_token' => $consent->inertiaProps('authToken'),
            'workspace' => $team->id,
            'scopes' => $scopes ?? Scopes::grantableIds(),
        ])->assertRedirect();

        parse_str((string) parse_url((string) $approved->headers->get('Location'), PHP_URL_QUERY), $query);

        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'code' => $query['code'] ?? '',
            'code_verifier' => $verifier,
        ])->assertOk();

        return [
            'access_token' => (string) $tokens->json('access_token'),
            'refresh_token' => (string) $tokens->json('refresh_token'),
            'client_id' => $clientId,
        ];
    }

    /**
     * One JSON-RPC request to `/mcp`, the way a client sends it.
     *
     * @param  array<string, mixed>  $params
     */
    public function rpc(?string $token, string $method, array $params = []): HttpResponse
    {
        // A guard remembers who it authenticated; every call here is a new request by someone else.
        Auth::forgetGuards();

        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], array_filter([
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => $token === null ? null : "Bearer {$token}",
        ]));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function callTool(string $token, string $name, array $arguments = []): HttpResponse
    {
        return $this->rpc($token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
    }
}
