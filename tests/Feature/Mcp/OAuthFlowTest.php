<?php

use App\Enums\TeamRole;
use App\Mcp\OAuth\PassportKeys;
use App\Mcp\OAuth\Scopes;
use App\Models\Team;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\Passport;
use League\OAuth2\Server\ResourceServer;
use Tests\Feature\Mcp\Support\UsesMcp;

uses(UsesMcp::class);

beforeEach(function () {
    $this->useTestKeys();
    $this->withoutVite();

    [$this->user, $this->team] = $this->mcpWorkspace();
});

/**
 * The query string an MCP client opens the consent screen with.
 *
 * @param  array<string, string>  $overrides
 */
function authorizeUrl(string $clientId, array $overrides = []): string
{
    return '/oauth/authorize?'.http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => 'http://localhost:33418/callback',
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'state-123',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', 'verifier', true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        ...$overrides,
    ]);
}

/*
| Discovery and registration
*/
it('answers an unauthenticated client with a 401 that says where to sign in', function () {
    $response = $this->rpc(null, 'tools/list')->assertUnauthorized();

    expect($response->headers->get('WWW-Authenticate'))
        ->toContain('Bearer')
        ->toContain('resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');

    $this->rpc('not-a-token', 'tools/list')->assertUnauthorized();
});

it('publishes the protected resource and authorization server metadata', function () {
    $this->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertJsonPath('resource', url('/mcp'))
        ->assertJsonPath('authorization_servers', [url('/')])
        ->assertJsonPath('scopes_supported.0', 'mcp:use');

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('issuer', url('/'))
        ->assertJsonPath('authorization_endpoint', url('/oauth/authorize'))
        ->assertJsonPath('token_endpoint', url('/oauth/token'))
        ->assertJsonPath('registration_endpoint', url('/oauth/register'))
        ->assertJsonPath('code_challenge_methods_supported', ['S256'])
        ->assertJsonPath('grant_types_supported', ['authorization_code', 'refresh_token']);
});

it('lets a client register itself as a public client', function () {
    $response = $this->postJson('/oauth/register', [
        'client_name' => 'Claude',
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'http://localhost:33418/callback', 'claude://callback'],
    ])->assertCreated()
        ->assertJsonPath('token_endpoint_auth_method', 'none')
        ->assertJsonPath('grant_types', ['authorization_code', 'refresh_token']);

    $client = Passport::client()->newQuery()->findOrFail($response->json('client_id'));

    expect($client->name)->toBe('Claude')
        ->and($client->confidential())->toBeFalse()
        ->and($response->json('scope'))->toContain('posts:write');
});

it('refuses redirect addresses that are plain http elsewhere or an unknown app scheme', function (string $uri) {
    $this->postJson('/oauth/register', ['client_name' => 'Nope', 'redirect_uris' => [$uri]])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');

    expect(Passport::client()->newQuery()->count())->toBe(0);
})->with(['http://evil.example/callback', 'javascript://x/alert', 'not a url']);

/*
| Consent
*/
it('sends a guest to sign in first', function () {
    $this->get(authorizeUrl($this->registerClient()))->assertRedirect(route('login'));
});

it('requires PKCE with S256', function () {
    $client = $this->registerClient();
    $this->actingAs($this->user);

    $this->get(authorizeUrl($client, ['code_challenge_method' => 'plain']))
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');

    $url = authorizeUrl($client);
    $this->get(preg_replace('/&code_challenge=[^&]+/', '', $url))->assertStatus(400);
});

it('shows the app, the workspaces the person can pick and the scopes', function () {
    // Free includes MCP, so a plan without it is made with an override.
    $other = Team::factory()->create(['name' => 'Free tier', 'limit_overrides' => ['mcp.access' => ['value' => false]]]);
    $other->members()->attach($this->user, ['role' => TeamRole::Editor->value]);

    $this->actingAs($this->user)
        ->get(authorizeUrl($this->registerClient('Claude')))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('oauth/authorize')
            ->where('app.name', 'Claude')
            ->where('app.returnsTo', 'localhost')
            ->has('authToken')
            ->where('workspaces', function ($workspaces) use ($other) {
                $byId = collect($workspaces)->keyBy('id');

                // Every workspace the person is in is listed; one whose plan has no MCP cannot be picked.
                return $byId->has($this->team->id)
                    && $byId[$this->team->id]['refusal'] === null
                    && $byId[$this->team->id]['role'] === 'owner'
                    && $byId[$other->id]['name'] === 'Free tier'
                    && $byId[$other->id]['refusal'] === 'Not included in this workspace\'s plan.';
            })
            ->has('scopes', count(Scopes::grantableIds()))
            ->where('scopes.0.id', 'workspace:read')
            ->etc());
});

it('asks again every time, also for an app that was connected before', function () {
    $tokens = $this->connect($this->user, $this->team);

    $this->actingAs($this->user)
        ->get(authorizeUrl($tokens['client_id']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('oauth/authorize')->etc());
});

it('refuses a workspace the person is not in, or whose plan has no MCP, and lets them pick again', function () {
    $foreign = Team::factory()->create();
    $free = Team::factory()->create(['limit_overrides' => ['mcp.access' => ['value' => false]]]);
    $free->members()->attach($this->user, ['role' => TeamRole::Owner->value]);

    $this->actingAs($this->user);

    foreach ([$foreign, $free] as $team) {
        $url = authorizeUrl($this->registerClient());
        $token = $this->get($url)->assertOk()->inertiaProps('authToken');

        $this->from($url)
            ->post('/oauth/authorize', ['auth_token' => $token, 'workspace' => $team->id, 'scopes' => ['posts:read']])
            ->assertRedirect($url)
            ->assertSessionHasErrors('workspace');
    }

    expect(Passport::token()->newQuery()->count())->toBe(0)
        ->and(Passport::authCode()->newQuery()->count())->toBe(0);
});

it('sends the person back to the app with an error when they refuse', function () {
    $url = authorizeUrl($this->registerClient());
    $token = $this->actingAs($this->user)->get($url)->inertiaProps('authToken');

    $location = (string) $this->delete('/oauth/authorize', ['auth_token' => $token])->assertRedirect()->headers->get('Location');

    expect($location)->toStartWith('http://localhost:33418/callback')->toContain('error=access_denied')->toContain('state=state-123');
});

/*
| Tokens
*/
it('issues a short-lived token bound to the chosen workspace and scopes, and audits it', function () {
    $tokens = $this->connect($this->user, $this->team, ['workspace:read', 'posts:read']);

    $token = Passport::token()->newQuery()->sole();

    expect($token->user_id)->toBe($this->user->id)
        ->and($token->scopes)->toBe(['mcp:use', 'workspace:read', 'posts:read', "ws:{$this->team->id}"])
        ->and((int) now()->diffInMinutes($token->expires_at, true))->toBeBetween(58, 61);

    $entry = auditEntry('mcp.app.connected');

    expect($entry?->team_id)->toBe($this->team->id)
        ->and($entry?->actor_id)->toBe($this->user->id)
        ->and($entry?->changes['scopes'])->toBe(['workspace:read', 'posts:read']);

    $this->callTool($tokens['access_token'], 'get_workspace')
        ->assertOk()
        ->assertJsonPath('result.structuredContent.id', $this->team->id)
        ->assertJsonPath('result.structuredContent.scopes', ['workspace:read', 'posts:read']);
});

it('cannot be talked into a workspace by a client that asks for the scope itself', function () {
    $other = Team::factory()->create();
    $other->members()->attach($this->user, ['role' => TeamRole::Owner->value]);
    $this->allowMcp($other);

    $client = $this->registerClient();
    $url = authorizeUrl($client, ['scope' => "mcp:use ws:{$other->id}"]);

    $token = $this->actingAs($this->user)->get($url)->assertOk()->inertiaProps('authToken');

    $this->post('/oauth/authorize', ['auth_token' => $token, 'workspace' => $this->team->id, 'scopes' => ['posts:read']])->assertRedirect();

    // Whatever was asked for, the code carries the workspace the person picked, and only that one.
    $scopes = json_decode((string) Passport::authCode()->newQuery()->sole()->scopes, true);

    expect($scopes)->toBe(['mcp:use', 'posts:read', "ws:{$this->team->id}"]);
});

it('refuses a code without the PKCE verifier it was made for', function () {
    $client = $this->registerClient();
    $token = $this->actingAs($this->user)->get(authorizeUrl($client))->inertiaProps('authToken');

    $location = (string) $this->post('/oauth/authorize', ['auth_token' => $token, 'workspace' => $this->team->id, 'scopes' => ['posts:read']])->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client,
        'redirect_uri' => 'http://localhost:33418/callback',
        'code' => $query['code'],
        'code_verifier' => Str::random(64),
    ])->assertStatus(400);

    expect(Passport::token()->newQuery()->count())->toBe(0);
});

it('renews with a refresh token that changes on every use and keeps the workspace', function () {
    $tokens = $this->connect($this->user, $this->team, ['workspace:read']);

    $renewed = $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $tokens['client_id'],
        'refresh_token' => $tokens['refresh_token'],
    ])->assertOk();

    expect($renewed->json('refresh_token'))->not->toBe($tokens['refresh_token']);

    // The old pair is dead; the new one acts in the same workspace.
    $this->callTool($tokens['access_token'], 'get_workspace')->assertUnauthorized();
    $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $tokens['client_id'], 'refresh_token' => $tokens['refresh_token']])->assertStatus(400);

    $this->callTool($renewed->json('access_token'), 'get_workspace')
        ->assertOk()
        ->assertJsonPath('result.structuredContent.id', $this->team->id);
});

it('cannot widen its scopes or change workspace when it renews', function () {
    $other = Team::factory()->create();
    $other->members()->attach($this->user, ['role' => TeamRole::Owner->value]);

    $tokens = $this->connect($this->user, $this->team, ['workspace:read']);

    $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $tokens['client_id'],
        'refresh_token' => $tokens['refresh_token'],
        'scope' => "mcp:use posts:write ws:{$other->id}",
    ])->assertStatus(400);
});

/*
| The keys
*/
it('makes the signing keys the first time they are needed', function () {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'zenister-keys-'.Str::random(8);
    Passport::loadKeysFrom($directory);

    try {
        expect(PassportKeys::exist())->toBeFalse();

        // Anything that checks a token needs the keys.
        app(ResourceServer::class);

        $made = PassportKeys::exist();
        $private = (string) file_get_contents($directory.DIRECTORY_SEPARATOR.PassportKeys::PRIVATE_KEY);
    } finally {
        array_map('unlink', glob($directory.DIRECTORY_SEPARATOR.'*') ?: []);
        @rmdir($directory);
        $this->useTestKeys();
    }

    expect($made)->toBeTrue()->and($private)->toContain('PRIVATE KEY');
});
