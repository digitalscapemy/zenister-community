<?php

use App\Api\ApiScope;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use App\Enums\ChannelStatus;
use App\Enums\TeamRole;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\ChannelCredential;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

/*
| Disconnecting a channel and connect links through the public API
| (docs/API.md 4.3, E08 and E11).
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X', 'handle' => '@ada']);
    $this->key = $this->apiKey($this->user, $this->team);
    $this->test = $this->apiKey($this->user, $this->team, live: false);

    $this->limits = function (array $overrides) {
        $this->team->forceFill(['limit_overrides' => [...$this->team->refresh()->limit_overrides, ...array_map(fn ($value) => ['value' => $value], $overrides)]])->save();
        app(Entitlements::class)->flush();
    };

    // The path and the query of a link, without the host.
    $this->local = fn (string $url) => parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
});

/*
| E08 · DELETE /channels/{id}
*/
it('disconnects a channel: the tokens go, the channel is gone for the API', function () {
    $path = 'channels/'.$this->chId($this->channel->id);

    $this->api($this->key, 'DELETE', $path)->assertNoContent();

    $channel = $this->channel->fresh();

    expect($channel->status)->toBe(ChannelStatus::Disconnected)
        ->and($channel->disconnected_at)->not->toBeNull()
        ->and(ChannelCredential::query()->where('channel_id', $channel->id)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'channel.disconnected')->where('team_id', $this->team->id)->count())->toBe(1);

    $this->api($this->key, 'GET', $path)->assertNotFound();
    $this->api($this->key, 'DELETE', $path)->assertNotFound()->assertJsonPath('code', 'resource_not_found');
});

it('refuses to disconnect for a test key, without the scope, for a role that cannot, and across workspaces', function () {
    $path = 'channels/'.$this->chId($this->channel->id);

    $this->api($this->test, 'DELETE', $path)->assertForbidden()->assertJsonPath('code', 'live_key_required');
    $this->api($this->apiKey($this->user, $this->team, [ApiScope::ChannelsRead]), 'DELETE', $path)
        ->assertForbidden()->assertJsonPath('code', 'insufficient_scope')->assertJsonPath('required_scope', 'channels:write');
    $this->api($this->apiKey($this->member($this->team, TeamRole::Editor), $this->team), 'DELETE', $path)
        ->assertForbidden()->assertJsonPath('code', 'role_forbidden')->assertJsonPath('required_role', 'admin');

    [$stranger, $other] = $this->apiWorkspace();
    $this->api($this->apiKey($stranger, $other), 'DELETE', $path)->assertNotFound();

    $this->api($this->key, 'DELETE', $path.'?force=true')->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');

    expect($this->channel->fresh()->status)->toBe(ChannelStatus::Active)
        ->and(ChannelCredential::query()->where('channel_id', $this->channel->id)->exists())->toBeTrue();
});

/*
| E11 · POST /connect_links
*/
it('makes a signed link that names the workspace and the platform and nothing of the key', function () {
    $response = $this->api($this->key, 'POST', 'connect_links', ['platform' => 'x'])
        ->assertCreated()
        ->assertJsonPath('platform', 'x')
        ->assertJsonPath('reconnect_channel_id', null)
        ->assertJsonPath('requires_sign_in', true)
        ->assertJsonPath('expires_at', '2026-11-18T02:30:00Z')
        ->assertJsonPath('created_at', '2026-11-18T02:00:00Z');

    $url = $response->json('url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect(parse_url($url, PHP_URL_PATH))->toBe('/connect-links/x')
        ->and(array_keys($query))->toEqualCanonicalizing(['workspace', 'expires', 'signature'])
        ->and($query['workspace'])->toBe($this->team->slug)
        ->and((int) $query['expires'])->toBe(now()->addMinutes(30)->getTimestamp());

    // Nothing of the key, of who made it, or of the member behind it.
    $key = ApiKey::query()->where('token_hash', ApiKey::hash($this->key))->sole();

    expect($url)->not->toContain($this->key)->not->toContain($key->id)->not->toContain($key->token_prefix)
        ->and($response->json())->not->toHaveKey('id');

    // How long it works is the caller's to say, within bounds.
    $this->api($this->key, 'POST', 'connect_links', ['platform' => 'x', 'expires_in_minutes' => 120])->assertCreated()->assertJsonPath('expires_at', '2026-11-18T04:00:00Z');
    $this->api($this->key, 'POST', 'connect_links', ['platform' => 'x', 'expires_in_minutes' => 2])->assertUnprocessable()->assertJsonPath('errors.0.field', 'expires_in_minutes');
    $this->api($this->key, 'POST', 'connect_links', ['platform' => 'x', 'expires_in_minutes' => 100000])->assertUnprocessable();
});

it('sends whoever opens the link through sign-in, and only a member who may connect goes on', function () {
    $link = ($this->local)($this->api($this->key, 'POST', 'connect_links', ['platform' => 'x'])->assertCreated()->json('url'));
    $start = route('connect.redirect', ['platform' => 'x', 'workspace' => $this->team->slug]);

    // Nobody is signed in by the link. (The API call above ran as the key's member in this same process.)
    Auth::forgetGuards();
    $this->get($link)->assertRedirect(route('login'));
    $this->assertGuest();

    // A member of another workspace, and a member here whose role cannot connect.
    [$stranger] = $this->workspace();
    $this->actingAs($stranger)->get($link)->assertForbidden();
    $this->actingAs($this->member($this->team, TeamRole::Editor))->get($link)->assertForbidden();

    // An admin of the workspace, who is not the member behind the key, goes on to the normal start as themselves.
    $admin = $this->member($this->team, TeamRole::Admin);
    $this->actingAs($admin)->get($link)->assertRedirect($start);
    $this->assertAuthenticatedAs($admin);

    // Changed by hand, or too old: the signature no longer holds.
    [, $other] = $this->workspace();
    $this->actingAs($admin)->get(str_replace("workspace={$this->team->slug}", "workspace={$other->slug}", $link))->assertForbidden();
    $this->actingAs($admin)->get(str_replace('/connect-links/x', '/connect-links/facebook', $link))->assertForbidden();
    $this->actingAs($admin)->get('/connect-links/x?workspace='.$this->team->slug)->assertForbidden();

    $this->travel(31)->minutes();
    $this->actingAs($admin)->get($link)->assertForbidden();
});

it('makes a link that reconnects a channel', function () {
    $response = $this->api($this->key, 'POST', 'connect_links', ['reconnect_channel_id' => $this->chId($this->channel->id)])
        ->assertCreated()
        ->assertJsonPath('platform', 'x')
        ->assertJsonPath('reconnect_channel_id', $this->chId($this->channel->id));

    parse_str((string) parse_url($response->json('url'), PHP_URL_QUERY), $query);
    expect($query['channel'])->toBe($this->channel->id);

    $this->actingAs($this->user)->get(($this->local)($response->json('url')))
        ->assertRedirect(route('connect.redirect', ['platform' => 'x', 'workspace' => $this->team->slug, 'channel' => $this->channel->id]));

    // Reconnecting needs no free seat for a channel; a new channel does.
    ($this->limits)([Limit::Channels->value => 1]);

    $this->api($this->key, 'POST', 'connect_links', ['reconnect_channel_id' => $this->chId($this->channel->id), 'platform' => 'x'])->assertCreated();
    $this->api($this->key, 'POST', 'connect_links', ['platform' => 'x'])
        ->assertStatus(402)
        ->assertJsonPath('code', 'plan_limit_reached')
        ->assertJsonPath('limit', 'channels')
        ->assertJsonPath('upgrade_url', url("/settings/workspaces/{$this->team->slug}/billing").'#plans');

    // A channel of another platform, of another workspace, or none at all.
    $this->api($this->key, 'POST', 'connect_links', ['reconnect_channel_id' => $this->chId($this->channel->id), 'platform' => 'bluesky'])
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'platform');

    [, $other] = $this->apiWorkspace();
    $this->api($this->key, 'POST', 'connect_links', ['reconnect_channel_id' => $this->chId($this->fakeChannel($other)->id)])
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'reconnect_channel_id')->assertJsonPath('errors.0.code', 'unknown_reference');
});

it('refuses a link nobody could use: unknown, switched off or not in the plan', function () {
    $this->api($this->key, 'POST', 'connect_links', ['platform' => 'myspace'])->assertUnprocessable()->assertJsonPath('errors.0.field', 'platform');
    $this->api($this->key, 'POST', 'connect_links', [])->assertUnprocessable()->assertJsonPath('errors.0.field', 'platform');
    $this->api($this->key, 'POST', 'connect_links', ['platform' => 'x', 'redirect_url' => 'https://example.com'])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');

    // Known, but no superadmin has switched it on.
    $this->api($this->key, 'POST', 'connect_links', ['platform' => 'linkedin'])
        ->assertStatus(503)
        ->assertJsonPath('code', 'connector_disabled')
        ->assertJsonPath('platform', 'linkedin');

    // Switched on, but the plan leaves it out.
    $this->planFor($this->team, [TeamEntitlements::CONNECTORS => ['bluesky']]);
    $this->allowApi($this->team->refresh());

    $this->api($this->key, 'POST', 'connect_links', ['platform' => 'x'])
        ->assertStatus(402)
        ->assertJsonPath('code', 'connector_not_in_plan')
        ->assertJsonPath('connector', 'x')
        ->assertJsonPath('upgrade_url', url("/settings/workspaces/{$this->team->slug}/billing").'#plans');
});

it('keeps connect links to live keys with channels:write whose member may connect', function () {
    $body = ['platform' => 'x'];

    $this->api($this->test, 'POST', 'connect_links', $body)->assertForbidden()->assertJsonPath('code', 'live_key_required');
    $this->api($this->apiKey($this->user, $this->team, [ApiScope::ChannelsRead]), 'POST', 'connect_links', $body)
        ->assertForbidden()->assertJsonPath('code', 'insufficient_scope')->assertJsonPath('required_scope', 'channels:write');
    $this->api($this->apiKey($this->member($this->team, TeamRole::Editor), $this->team), 'POST', 'connect_links', $body)
        ->assertForbidden()->assertJsonPath('code', 'role_forbidden');
});
