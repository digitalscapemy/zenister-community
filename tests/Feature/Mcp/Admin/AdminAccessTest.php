<?php

use App\Enums\AdminRole;
use App\Enums\UserStatus;
use App\Mcp\Admin\AdminConnections;
use App\Mcp\OAuth\ConnectedApps;
use App\Mcp\OAuth\Scopes;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\Passport;
use Tests\Feature\Mcp\Support\UsesAdminMcp;

uses(UsesAdminMcp::class);

beforeEach(function () {
    $this->useTestKeys();
    $this->withoutVite();

    $this->admin = superadmin();
});

/*
| Discovery
*/
it('describes the admin server in its own protected resource metadata', function () {
    $this->getJson('/.well-known/oauth-protected-resource/mcp/admin')
        ->assertOk()
        ->assertJsonPath('resource', url('/mcp/admin'))
        ->assertJsonPath('authorization_servers', [url('/')])
        ->assertJsonPath('scopes_supported', ['admin:use']);

    // The workspace server is described as before, without the admin scope.
    $workspace = $this->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertJsonPath('resource', url('/mcp'))
        ->json('scopes_supported');

    expect($workspace)->not->toContain('admin:use')->toContain('mcp:use');

    expect($this->getJson('/.well-known/oauth-authorization-server')->assertOk()->json('scopes_supported'))
        ->toContain('admin:use')
        ->toContain('mcp:use');
});

it('answers an unauthenticated client with a 401 that points at the admin metadata', function () {
    $response = $this->adminRpc(null, 'tools/list')->assertUnauthorized();

    expect($response->headers->get('WWW-Authenticate'))
        ->toBe('Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp/admin').'"');

    // `/mcp` keeps pointing at its own.
    expect($this->rpc(null, 'tools/list')->assertUnauthorized()->headers->get('WWW-Authenticate'))
        ->toContain('resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');

    $this->adminRpc('not-a-token', 'tools/list')->assertUnauthorized();
});

/*
| Consent
*/
it('shows the admin consent variant: no workspace picker, a warning, Allow for a superadmin', function () {
    $this->actingAs($this->admin)
        ->get($this->adminAuthorizeUrl($this->registerClient('Claude'), 'verifier'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('oauth/authorize')
            ->where('mode', 'admin')
            ->where('admin.allowed', true)
            ->where('admin.refusal', null)
            ->where('workspaces', [])
            ->where('scopes', [])
            ->etc());
});

it('gives the admin flow to a client that names the admin resource but asks for workspace scopes', function () {
    $this->actingAs($this->admin)
        ->get($this->adminAuthorizeUrl($this->registerClient(), 'verifier', ['scope' => 'mcp:use posts:read']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mode', 'admin')->etc());

    // And admin:use mixed into workspace scopes is the admin flow too.
    $this->actingAs($this->admin)
        ->get($this->adminAuthorizeUrl($this->registerClient(), 'verifier', ['scope' => 'mcp:use posts:read admin:use', 'resource' => url('/mcp')]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mode', 'admin')->etc());
});

it('grants exactly admin:use to a superadmin, and audits it', function () {
    $tokens = $this->connectAdmin($this->admin, ['scope' => 'mcp:use posts:read admin:use']);

    $token = Passport::token()->newQuery()->sole();

    expect($token->scopes)->toBe([Scopes::ADMIN])
        ->and($token->user_id)->toBe($this->admin->id);

    $entry = auditEntry('mcp.admin_app.connected');

    expect($entry?->actor_id)->toBe($this->admin->id)
        ->and($entry?->changes['scopes'])->toBe(['admin:use']);

    $this->adminRpc($tokens['access_token'], 'tools/list')->assertOk();
});

it('refuses the admin consent to someone who is not a superadmin, also when the form is sent by hand', function () {
    [$member] = $this->mcpWorkspace();
    $clientId = $this->registerClient();

    $consent = $this->actingAs($member)
        ->get($this->adminAuthorizeUrl($clientId, 'verifier'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('mode', 'admin')
            ->where('admin.allowed', false)
            ->where('admin.refusal', fn ($refusal) => is_string($refusal) && str_contains($refusal, 'superadmin'))
            ->etc());

    $this->post('/oauth/authorize', ['auth_token' => $consent->inertiaProps('authToken'), 'mode' => 'admin'])
        ->assertSessionHasErrors('admin');

    expect(Passport::authCode()->newQuery()->count())->toBe(0);

    // A superadmin without two-factor is refused the same way.
    $noTwoFactor = superadmin(twoFactor: false);

    $consent = $this->actingAs($noTwoFactor)->get($this->adminAuthorizeUrl($clientId, 'verifier'))->assertOk();
    $this->post('/oauth/authorize', ['auth_token' => $consent->inertiaProps('authToken'), 'mode' => 'admin'])
        ->assertSessionHasErrors('admin');

    expect(Passport::authCode()->newQuery()->count())->toBe(0);
});

it('never turns an admin request into a workspace grant, nor a workspace request into an admin one', function () {
    [, $team] = $this->mcpWorkspace();
    $team->members()->attach($this->admin, ['role' => 'owner']);

    // An admin request answered with the workspace form.
    $consent = $this->actingAs($this->admin)->get($this->adminAuthorizeUrl($this->registerClient(), 'verifier'))->assertOk();
    $this->post('/oauth/authorize', ['auth_token' => $consent->inertiaProps('authToken'), 'workspace' => $team->id, 'scopes' => ['posts:read']])
        ->assertRedirect();

    expect(json_decode((string) Passport::authCode()->newQuery()->sole()->scopes, true))->toBe([Scopes::ADMIN]);

    Passport::authCode()->newQuery()->delete();

    // A workspace request answered with the admin form.
    $consent = $this->get($this->adminAuthorizeUrl($this->registerClient(), 'verifier', ['scope' => 'mcp:use', 'resource' => url('/mcp')]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('mode', 'workspace')->etc());

    $this->post('/oauth/authorize', ['auth_token' => $consent->inertiaProps('authToken'), 'mode' => 'admin'])
        ->assertSessionHasErrors('admin');

    expect(Passport::authCode()->newQuery()->count())->toBe(0);
});

/*
| Tokens on the wrong server
*/
it('refuses a workspace token on /mcp/admin and an admin token on /mcp', function () {
    [$owner, $team] = $this->mcpWorkspace();
    $owner->forceFill(['admin_role' => AdminRole::Superadmin, 'two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();

    $workspaceToken = $this->connect($owner->fresh(), $team)['access_token'];
    $this->adminRpc($workspaceToken, 'tools/list')->assertUnauthorized();

    $adminToken = $this->connectAdmin($this->admin)['access_token'];
    $this->rpc($adminToken, 'tools/list')->assertUnauthorized();
    $this->adminRpc($adminToken, 'tools/list')->assertOk();
});

it('cuts a superadmin off at once when they are suspended or demoted', function () {
    $token = $this->connectAdmin($this->admin)['access_token'];

    $this->adminCall($token, 'list_users')->assertOk()->assertJsonPath('result.isError', false);

    $this->admin->forceFill(['status' => UserStatus::Suspended])->save();
    $this->adminCall($token, 'list_users')->assertUnauthorized();

    $this->admin->forceFill(['status' => UserStatus::Active])->save();
    $this->adminCall($token, 'list_users')->assertOk();

    $this->admin->forceFill(['admin_role' => null])->save();
    $this->adminCall($token, 'list_users')->assertUnauthorized();
});

it('lists the admin tools to a connected client and tells it how to work', function () {
    $token = $this->connectAdmin($this->admin)['access_token'];

    $this->adminRpc($token, 'initialize', [
        'protocolVersion' => '2025-06-18',
        'capabilities' => (object) [],
        'clientInfo' => ['name' => 'claude-ai', 'version' => '1.0'],
    ])->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'Zenister Admin')
        ->assertJsonPath('result.instructions', fn ($text) => str_contains($text, 'SUPERADMIN') && str_contains($text, 'DRAFT'));

    $names = collect($this->adminRpc($token, 'tools/list')->assertOk()->json('result.tools'))->pluck('name')->all();

    expect($names)->toBe([
        'get_platform_stats', 'list_audit_logs',
        'list_users', 'get_user', 'suspend_user', 'unsuspend_user',
        'list_workspaces', 'get_workspace', 'change_workspace_plan',
        'list_plans', 'update_plan', 'list_subscriptions', 'list_payments', 'list_invoices',
        'list_coupons', 'create_coupon', 'archive_coupon',
        'list_connectors', 'set_connector_enabled',
        'list_blog_posts', 'get_blog_post', 'create_blog_post', 'update_blog_post',
        'publish_blog_post', 'unpublish_blog_post', 'delete_blog_post', 'upload_blog_image',
    ]);
});

it('keeps admin connections out of the workspace Connected apps list', function () {
    $this->connectAdmin($this->admin);

    expect(app(ConnectedApps::class)->for($this->admin))->toBe([])
        ->and(app(AdminConnections::class)->for($this->admin))->toHaveCount(1);

    $clientId = app(AdminConnections::class)->for($this->admin)[0]['client_id'];

    expect(app(AdminConnections::class)->revoke($this->admin, $clientId))->toBe(1)
        ->and(app(AdminConnections::class)->for($this->admin))->toBe([])
        ->and(auditEntry('mcp.admin_app.revoked'))->not->toBeNull();
});

it('shows superadmins the admin server address and their connected apps in /admin', function () {
    $this->connectAdmin($this->admin);

    $this->actingAs($this->admin)
        ->get('/admin/ai-agent')
        ->assertOk()
        ->assertSee(url('/mcp/admin'))
        ->assertSee('Add custom connector')
        ->assertSee('Claude');

    [$member] = $this->mcpWorkspace();

    $this->actingAs($member)->get('/admin/ai-agent')->assertForbidden();
});
