<?php

use App\Api\ApiScope;
use App\Enums\TeamRole;
use App\Models\ApiKey;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->path = "/settings/workspaces/{$this->team->slug}/api-keys";

    // The screen is new: the built assets do not know its page yet.
    $this->withoutVite();
    $this->actingAs($this->user);

    $this->form = fn (array $overrides = []) => [
        'name' => 'Production server',
        'mode' => 'live',
        'scopes' => ['posts:read', 'posts:write'],
        ...$overrides,
    ];
});

it('shows the keys of the workspace, never a key itself', function () {
    $token = $this->apiKey($this->user, $this->team, [ApiScope::PostsRead], name: 'Reporting');
    $this->apiKey($this->user, $this->team, live: false, name: 'Revoked one');
    ApiKey::query()->where('name', 'Revoked one')->update(['revoked_at' => now()]);

    // A key of another workspace.
    [$other, $otherTeam] = $this->apiWorkspace();
    $this->apiKey($other, $otherTeam, name: 'Not ours');

    $response = $this->get($this->path)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('settings/api-keys')
        ->where('workspace', ['name' => $this->team->name, 'slug' => $this->team->slug])
        ->where('apiEnabled', true)
        ->where('baseUrl', url('/api/v1'))
        ->has('scopes', count(ApiScope::available()))
        ->where('scopes.0', ['value' => 'workspace:read', 'label' => 'Workspace', 'description' => 'Read the workspace, its usage and what its plan includes.'])
        ->has('keys', 1)
        ->where('keys.0.name', 'Reporting')
        ->where('keys.0.mode', 'live')
        ->where('keys.0.masked', substr($token, 0, 13).'…'.substr($token, -4))
        ->where('keys.0.scopes', ['posts:read'])
        ->where('keys.0.created_by', $this->user->name)
        ->where('keys.0.created_at', '2026-11-18T02:00:00Z')
        ->where('keys.0.last_used_at', null)
        ->where('keys.0.expired', false)
        ->has('revokedKeys', 1)
        ->where('revokedKeys.0.name', 'Revoked one')
        ->where('revokedKeys.0.mode', 'test'));

    expect($response->getContent())->not->toContain($token)->not->toContain(ApiKey::hash($token));
});

it('creates a key, shows it once, and stores only its hash', function () {
    $response = $this->post($this->path, ($this->form)(['expires_in_days' => 30]))
        ->assertRedirect($this->path)
        ->assertSessionHasNoErrors();

    $key = ApiKey::query()->sole();
    // The key is flashed to the next page, and is nowhere else.
    $token = collect($response->getSession()->all())->flatten()->first(fn ($value) => is_string($value) && str_starts_with($value, 'zen_live_'));

    expect($token)->toMatch('/^zen_live_[A-Za-z0-9]{40}$/')
        ->and($key->token_hash)->toBe(hash('sha256', $token))
        ->and($key->team_id)->toBe($this->team->id)
        ->and($key->created_by)->toBe($this->user->id)
        ->and($key->livemode)->toBeTrue()
        ->and($key->scopes)->toBe(['posts:read', 'posts:write'])
        ->and($key->expires_at?->toIso8601String())->toBe('2026-12-18T02:00:00+00:00')
        ->and(json_encode($key->getAttributes()))->not->toContain($token);

    // The key works right away, and only for what it was given.
    auth()->logout();
    $this->api($token, 'GET', 'posts')->assertOk();
    $this->api($token, 'GET', 'channels')->assertForbidden()->assertJsonPath('code', 'insufficient_scope');

    $entry = auditEntry('api_key.created');

    expect($entry?->team_id)->toBe($this->team->id)
        ->and($entry->actor_id)->toBe($this->user->id)
        ->and($entry->subject_id)->toBe($key->id)
        ->and($entry->changes)->toBe(['mode' => 'live', 'scopes' => ['posts:read', 'posts:write'], 'expires_at' => '2026-12-18T02:00:00+00:00'])
        ->and(json_encode($entry->getAttributes()))->not->toContain($token);
});

it('shows the new key on the next page and never again', function () {
    $this->post($this->path, ($this->form)())->assertRedirect($this->path);

    $token = null;

    $this->get($this->path)->assertOk()->assertInertia(function (Assert $page) use (&$token) {
        $token = data_get($page->toArray(), 'flash.apiKey.token');

        $page->where('keys.0.name', 'Production server');
    });

    expect($token)->toMatch('/^zen_live_[A-Za-z0-9]{40}$/');

    $again = $this->get($this->path)->assertOk();

    expect($again->getContent())->not->toContain($token);
});

it('creates a test key', function () {
    $this->post($this->path, ($this->form)(['mode' => 'test', 'name' => 'Sandbox']))->assertRedirect($this->path);

    $key = ApiKey::query()->sole();

    expect($key->livemode)->toBeFalse()
        ->and($key->token_prefix)->toStartWith('zen_test_')
        ->and($key->expires_at)->toBeNull();
});

it('refuses a key without a name, a mode or anything to do', function () {
    $this->post($this->path, ($this->form)(['name' => '']))->assertSessionHasErrors('name');
    $this->post($this->path, ($this->form)(['mode' => 'sandbox']))->assertSessionHasErrors('mode');
    $this->post($this->path, ($this->form)(['scopes' => []]))->assertSessionHasErrors('scopes');
    $this->post($this->path, ($this->form)(['scopes' => ['posts:read', 'everything']]))->assertSessionHasErrors('scopes.1');
    // Every scope of the vocabulary has endpoints now; a name outside it is still refused.
    $this->post($this->path, ($this->form)(['scopes' => ['members:delete']]))->assertSessionHasErrors('scopes.0');

    expect(ApiKey::query()->count())->toBe(0);
});

it('only lets admins and owners see, create and revoke keys', function (TeamRole $role, bool $allowed) {
    $member = $this->member($this->team, $role);
    $this->apiKey($this->user, $this->team, name: 'Existing');
    $existing = ApiKey::query()->sole();

    $this->actingAs($member);

    $this->get($this->path)->assertStatus($allowed ? 200 : 403);
    $this->post($this->path, ($this->form)())->assertStatus($allowed ? 302 : 403);
    $this->delete("{$this->path}/{$existing->id}")->assertStatus($allowed ? 302 : 403);

    expect(ApiKey::query()->count())->toBe($allowed ? 2 : 1)
        ->and($existing->fresh()->isRevoked())->toBe($allowed);
})->with([
    'admin' => [TeamRole::Admin, true],
    'editor' => [TeamRole::Editor, false],
    'contributor' => [TeamRole::Contributor, false],
    'viewer' => [TeamRole::Viewer, false],
]);

it('keeps the screen and its keys to members of the workspace', function () {
    [$stranger] = $this->apiWorkspace();
    $this->apiKey($this->user, $this->team);
    $key = ApiKey::query()->sole();

    $this->actingAs($stranger);

    $this->get($this->path)->assertForbidden();
    $this->post($this->path, ($this->form)())->assertForbidden();
    $this->delete("{$this->path}/{$key->id}")->assertForbidden();

    expect(ApiKey::query()->count())->toBe(1)->and($key->fresh()->isRevoked())->toBeFalse();
});

it('does not revoke a key of another workspace through this one', function () {
    [$other, $otherTeam] = $this->apiWorkspace();
    $this->apiKey($other, $otherTeam);
    $theirs = ApiKey::query()->sole();

    $this->delete("{$this->path}/{$theirs->id}")->assertNotFound();
    $this->delete("{$this->path}/not-an-id")->assertNotFound();

    expect($theirs->fresh()->isRevoked())->toBeFalse();
});

it('revokes a key: it stops working at once and stays in the list as revoked', function () {
    $token = $this->apiKey($this->user, $this->team, name: 'Old server');
    $key = ApiKey::query()->sole();

    $this->delete("{$this->path}/{$key->id}")->assertRedirect($this->path);

    expect($key->fresh()->revoked_at?->toIso8601String())->toBe('2026-11-18T02:00:00+00:00')
        ->and($key->fresh()->revoked_by)->toBe($this->user->id)
        ->and(auditEntry('api_key.revoked')?->subject_id)->toBe($key->id);

    $this->get($this->path)->assertInertia(fn (Assert $page) => $page->has('keys', 0)->has('revokedKeys', 1)->where('revokedKeys.0.revoked_at', '2026-11-18T02:00:00Z'));

    auth()->logout();
    $this->api($token, 'GET', 'workspace')->assertUnauthorized()->assertJsonPath('code', 'invalid_credentials');
});

it('cannot create a key when the plan has no API access, and says so', function () {
    $this->allowApi($this->team, enabled: false);

    $this->get($this->path)->assertOk()->assertInertia(fn (Assert $page) => $page->where('apiEnabled', false));

    $this->from($this->path)->post($this->path, ($this->form)())
        ->assertRedirect($this->path)
        ->assertSessionHasErrors('entitlement');

    expect(ApiKey::query()->count())->toBe(0);
});

it('cannot create keys without end', function () {
    config(['api.max_keys' => 2]);

    $this->post($this->path, ($this->form)())->assertSessionHasNoErrors();
    $this->post($this->path, ($this->form)())->assertSessionHasNoErrors();
    $this->post($this->path, ($this->form)())->assertSessionHasErrors('name');

    // A revoked key makes room.
    $this->delete("{$this->path}/".ApiKey::query()->firstOrFail()->id);
    $this->post($this->path, ($this->form)())->assertSessionHasNoErrors();

    expect(ApiKey::query()->active()->count())->toBe(2);
});
