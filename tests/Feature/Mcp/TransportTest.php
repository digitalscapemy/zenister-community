<?php

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Entitlements\UsageMeter;
use Illuminate\Console\Scheduling\Schedule;
use Tests\Feature\Api\Support\UsesApi;
use Tests\Feature\Mcp\Support\UsesMcp;

uses(UsesMcp::class, UsesApi::class);

/*
| What sits around the tools: cross-origin access for browser clients, the
| plan gate on the protocol itself, `upgrade_url` on plan refusals, and the
| clean-up of old tokens.
*/

it('answers a browser\'s preflight for the MCP server and the OAuth endpoints', function (string $method, string $path) {
    $this->call('OPTIONS', $path, server: [
        'HTTP_ORIGIN' => 'https://client.example.com',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => $method,
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization, content-type, mcp-protocol-version',
    ])
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeaderMissing('Access-Control-Allow-Credentials');
})->with([
    'the server' => ['POST', '/mcp'],
    'resource metadata' => ['GET', '/.well-known/oauth-protected-resource'],
    'server metadata' => ['GET', '/.well-known/oauth-authorization-server'],
    'client registration' => ['POST', '/oauth/register'],
    'tokens' => ['POST', '/oauth/token'],
    'the public API' => ['GET', '/api/v1/workspace'],
]);

it('lets a page read where to sign in, and keeps the app\'s own pages closed to other origins', function () {
    $origin = ['Origin' => 'https://client.example.com'];

    // The 401 a client starts from: the header that names the metadata must be readable.
    // A client on this machine (the MCP Inspector) is an origin the server itself accepts.
    $refused = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Origin' => 'http://localhost:6274'])->assertUnauthorized();

    expect($refused->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and((string) $refused->headers->get('Access-Control-Expose-Headers'))->toContain('WWW-Authenticate')->toContain('Mcp-Session-Id');

    $this->getJson('/.well-known/oauth-protected-resource', $origin)->assertOk()->assertHeader('Access-Control-Allow-Origin', '*');
    $this->postJson('/oauth/register', ['client_name' => 'Web client', 'redirect_uris' => ['https://client.example.com/callback']], $origin)
        ->assertCreated()->assertHeader('Access-Control-Allow-Origin', '*');

    // Which other origins may talk to the server is laravel/mcp's own list (`mcp.allowed_origins`), asked before sign-in.
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $origin)->assertForbidden();

    config(['mcp.allowed_origins' => ['https://client.example.com']]);
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $origin)->assertUnauthorized()->assertHeader('Access-Control-Allow-Origin', '*');

    // The consent page and the sign-in are the app's: no other origin may call them.
    $this->get('/oauth/authorize', $origin)->assertHeaderMissing('Access-Control-Allow-Origin');
    $this->get('/login', $origin)->assertHeaderMissing('Access-Control-Allow-Origin');
});

it('reads the origins of browser clients from MCP_ALLOWED_ORIGINS, and lets none in by default', function () {
    // Nothing is listed unless the installation says so: this app and localhost pass by laravel/mcp's own rule.
    expect(config('mcp.allowed_origins'))->toBe([]);

    $list = fn (array $headers) => $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $headers);

    $list(['Origin' => rtrim((string) config('app.url'), '/')])->assertUnauthorized();
    $list(['Origin' => 'http://127.0.0.1:5173'])->assertUnauthorized();
    $list([])->assertUnauthorized();
    $list(['Origin' => 'https://client.example.com'])->assertForbidden()->assertJsonPath('error.message', 'Forbidden: The request origin is not allowed.');

    // The value of the environment variable, as config/mcp.php reads it.
    putenv('MCP_ALLOWED_ORIGINS=https://client.example.com , https://other.example.com:8443,');
    $_ENV['MCP_ALLOWED_ORIGINS'] = $_SERVER['MCP_ALLOWED_ORIGINS'] = 'https://client.example.com , https://other.example.com:8443,';

    try {
        config(['mcp.allowed_origins' => (require config_path('mcp.php'))['allowed_origins']]);
    } finally {
        putenv('MCP_ALLOWED_ORIGINS');
        unset($_ENV['MCP_ALLOWED_ORIGINS'], $_SERVER['MCP_ALLOWED_ORIGINS']);
    }

    expect(config('mcp.allowed_origins'))->toBe(['https://client.example.com', 'https://other.example.com:8443']);

    $list(['Origin' => 'https://client.example.com'])->assertUnauthorized();
    $list(['Origin' => 'https://other.example.com:8443'])->assertUnauthorized();
    $list(['Origin' => 'https://evil.example.com'])->assertForbidden();

    config(['mcp.allowed_origins' => ['*']]);
    $list(['Origin' => 'https://evil.example.com'])->assertUnauthorized();
});

it('refuses the protocol itself when the plan has no MCP, without counting a call', function () {
    [$user, $team] = $this->mcpWorkspace();
    $token = $this->connect($user, $team)['access_token'];

    $this->rpc($token, 'tools/list')->assertOk()->assertJsonCount(42, 'result.tools');

    // The plan loses MCP: the token still signs in, but nothing answers.
    $team->forceFill(['limit_overrides' => [...$team->limit_overrides, Feature::Mcp->value => ['value' => false]]])->save();
    app(Entitlements::class)->flush();

    $used = fn () => app(UsageMeter::class)->used($team, Limit::ApiCallsMonthly);
    $before = $used();
    $url = url("/settings/workspaces/{$team->slug}/billing").'#plans';

    foreach (['initialize', 'tools/list', 'ping'] as $method) {
        $this->rpc($token, $method)
            ->assertOk()
            ->assertJsonMissingPath('result')
            ->assertJsonPath('id', 1)
            ->assertJsonPath('error.data.code', 'feature_not_in_plan')
            ->assertJsonPath('error.data.feature', 'mcp')
            ->assertJsonPath('error.data.upgrade_url', $url);
    }

    // A notification has no id to answer to.
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json, text/event-stream'])
        ->assertStatus(402)->assertJsonPath('code', 'feature_not_in_plan');

    // A tool call is refused by the tool, as before, and says where to upgrade.
    $this->callTool($token, 'get_workspace')
        ->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.structuredContent.code', 'feature_not_in_plan')
        ->assertJsonPath('result.structuredContent.upgrade_url', $url);

    expect($used())->toBe($before);
});

it('says where to upgrade when the API refuses for the plan', function () {
    [$user, $team] = $this->apiWorkspace();
    $key = $this->apiKey($user, $team);
    $url = url("/settings/workspaces/{$team->slug}/billing").'#plans';

    // The Inbox is not in the plan.
    $team->forceFill(['limit_overrides' => [...($team->limit_overrides ?? []), Feature::Inbox->value => ['value' => false]]])->save();
    app(Entitlements::class)->flush();
    $this->api($key, 'GET', 'threads')->assertStatus(402)->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('upgrade_url', $url);

    // The month's API calls are used up.
    $this->allowApi($team, 2);
    $this->api($key, 'GET', 'workspace')->assertOk();
    $this->api($key, 'GET', 'workspace')->assertStatus(429)->assertJsonPath('code', 'api_quota_exceeded')->assertJsonPath('upgrade_url', $url);

    // API access itself is gone.
    $this->allowApi($team, enabled: false);
    $this->api($key, 'GET', 'workspace')->assertStatus(402)->assertJsonPath('feature', 'api')->assertJsonPath('upgrade_url', $url);
});

it('purges revoked and expired OAuth tokens every day', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'passport:purge'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('10 3 * * *');
});
