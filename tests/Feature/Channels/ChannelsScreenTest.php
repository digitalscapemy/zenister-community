<?php

use App\Connectors\Runtime\TokenSet;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use App\Enums\ChannelStatus;
use App\Enums\TeamRole;
use App\Models\Channel;
use App\Support\SafeHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Channels\ConnectsChannels;

uses(ConnectsChannels::class);

const SCREEN_APP_PASSWORD = 'abcd-efgh-ijkl-mnop';

beforeEach(function () {
    [$this->user, $this->team] = $this->workspace();
    $this->enableConnector('bluesky');
    $this->fakeDns();
    $this->actingAs($this->user);
});

afterEach(fn () => SafeHttp::resolveUsing(null));

/**
 * Fake Bluesky so that connecting creates the account with the given DID.
 */
function fakeBlueskyAccount($test, string $did = 'did:plc:ada'): void
{
    Http::fake([
        '*/xrpc/com.atproto.server.createSession' => Http::response([
            'did' => $did, 'handle' => 'ada.bsky.social',
            'accessJwt' => $test->fakeJwt(now()->addHours(2)->getTimestamp()),
            'refreshJwt' => $test->fakeJwt(now()->addDays(60)->getTimestamp()),
        ]),
        '*/xrpc/app.bsky.actor.getProfile*' => Http::response(['did' => $did, 'handle' => 'ada.bsky.social', 'displayName' => 'Ada']),
        '*/xrpc/com.atproto.server.deleteSession' => Http::response(''),
    ]);
}

function connectBluesky($test, array $extra = [])
{
    return $test->post('/app/channels/connect/bluesky', [
        'handle' => 'ada.bsky.social', 'app_password' => SCREEN_APP_PASSWORD, ...$extra,
    ]);
}

it('shows the empty screen with all fourteen platforms and their availability', function () {
    $this->enableConnector('x', ['client_id' => 'id', 'client_secret' => 'secret-0123456789']);
    $this->planFor($this->team, [Limit::Channels->value => 3, TeamEntitlements::CONNECTORS => ['bluesky', 'facebook']]);

    $this->get('/app/channels')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('channels')
        ->has('channels', 0)
        ->has('platforms', 14)
        ->where('limit', ['used' => 0, 'allowed' => 3])
        ->where('pendingCode', null)
        ->where('notice', null)
        // Enabled by the superadmin and in the plan.
        ->where('platforms.5.platform', 'bluesky')
        ->where('platforms.5.availability', 'available')
        ->where('platforms.5.auth', 'credentials')
        ->where('platforms.5.can_publish', true)
        ->has('platforms.5.connect_fields', 3)
        // Enabled by the superadmin, but not in this plan.
        ->where('platforms.4.platform', 'x')
        ->where('platforms.4.availability', 'not_in_plan')
        // In the plan, but nobody set it up.
        ->where('platforms.0.platform', 'facebook')
        ->where('platforms.0.availability', 'unavailable')
        ->where('platforms.13.platform', 'wordpress')
        ->where('platforms.13.availability', 'unavailable'));
});

it('lists the workspace\'s channels without any secret', function () {
    $channel = $this->channelWithTokens($this->team, 'bluesky', new TokenSet('secret-access-token', 'secret-refresh-token', extra: ['username' => 'secret-extra']), [
        'name' => 'Ada', 'handle' => '@ada.bsky.social',
    ]);
    Channel::factory()->disconnected()->create(['team_id' => $this->team->id]);
    Channel::factory()->create(); // another workspace

    $response = $this->get('/app/channels');

    $response->assertInertia(fn (Assert $page) => $page
        ->has('channels', 1)
        ->where('channels.0.id', $channel->id)
        ->where('channels.0.name', 'Ada')
        ->where('channels.0.status', 'active')
        ->where('channels.0.expiresAt', null)
        ->where('limit.used', 1));

    expect($response->getContent())
        ->not->toContain('secret-access-token')
        ->not->toContain('secret-refresh-token')
        ->not->toContain('secret-extra');
});

it('lets every role view channels but only owners and admins manage them', function (TeamRole $role, bool $manages) {
    [$member] = [$this->workspace($role)[0]];
    $this->team->members()->attach($member, ['role' => $role->value]);
    $member->switchTeam($this->team);

    $channel = $this->channelWithTokens($this->team, 'bluesky', new TokenSet('a', 'r'));
    fakeBlueskyAccount($this, 'did:plc:second');

    $this->actingAs($member->fresh());
    $base = '/app/channels';

    $this->get($base)->assertOk();

    $expect = fn ($response) => $manages ? $response->assertRedirect() : $response->assertForbidden();

    $expect(connectBluesky($this));
    $expect($this->get("/connect/bluesky?workspace={$this->team->slug}"));
    $expect($this->post("{$base}/{$channel->id}/check"));
    $expect($this->post("{$base}/{$channel->id}/pause"));
    $expect($this->post("{$base}/{$channel->id}/resume"));
    // The health check may have refreshed the name from the platform.
    $expect($this->delete("{$base}/{$channel->id}", ['name' => $channel->fresh()->name]));

    // A manager connected a second channel and disconnected the first; nobody else changed anything.
    expect(Channel::query()->where('team_id', $this->team->id)->count())->toBe($manages ? 2 : 1)
        ->and($channel->fresh()->disconnected_at === null)->toBe(! $manages)
        ->and($channel->fresh()->status)->toBe($manages ? ChannelStatus::Disconnected : ChannelStatus::Active);
})->with([
    'owner' => [TeamRole::Owner, true],
    'admin' => [TeamRole::Admin, true],
    'editor' => [TeamRole::Editor, false],
    'contributor' => [TeamRole::Contributor, false],
    'viewer' => [TeamRole::Viewer, false],
]);

it('is closed to people outside the workspace', function () {
    $channel = Channel::factory()->create(['team_id' => $this->team->id]);
    [$outsider] = $this->workspace();

    $this->actingAs($outsider);

    $this->get("/app/channels?workspace={$this->team->slug}")->assertForbidden();
    $this->post("/app/channels/connect/bluesky?workspace={$this->team->slug}")->assertForbidden();
    $this->delete("/app/channels/{$channel->id}?workspace={$this->team->slug}", ['name' => $channel->name])->assertForbidden();
    $this->get("/connect/bluesky?workspace={$this->team->slug}")->assertForbidden();
});

it('never reaches a channel of another workspace', function () {
    $foreign = Channel::factory()->create();
    $base = '/app/channels';

    $this->post("{$base}/{$foreign->id}/pause")->assertNotFound();
    $this->post("{$base}/{$foreign->id}/check")->assertNotFound();
    $this->delete("{$base}/{$foreign->id}", ['name' => $foreign->name])->assertNotFound();
    $this->post("{$base}/connect/bluesky", ['handle' => 'a.bsky.social', 'app_password' => SCREEN_APP_PASSWORD, 'channel' => $foreign->id])->assertNotFound();
    $this->post("{$base}/not-a-uuid/pause")->assertNotFound();

    expect($foreign->fresh()->status)->toBe(ChannelStatus::Active);
});

it('enforces the plan\'s channel limit on the server', function () {
    $this->planFor($this->team, [Limit::Channels->value => 2]);
    Channel::factory()->count(2)->create(['team_id' => $this->team->id]);
    fakeBlueskyAccount($this);

    connectBluesky($this)->assertSessionHasErrors('entitlement');

    expect(Channel::query()->where('team_id', $this->team->id)->count())->toBe(2);
    Http::assertNothingSent();

    $this->get('/app/channels')->assertInertia(fn (Assert $page) => $page->where('limit', ['used' => 2, 'allowed' => 2]));
});

it('answers API clients with a 402 problem when the limit is reached', function () {
    $this->planFor($this->team, [Limit::Channels->value => 0]);

    $this->postJson('/app/channels/connect/bluesky', ['handle' => 'ada.bsky.social', 'app_password' => SCREEN_APP_PASSWORD])
        ->assertStatus(402)
        ->assertJsonPath('code', 'plan_limit_reached')
        ->assertJsonPath('limit', 'channels');
});

it('counts the limit again when the connect finishes', function () {
    // One slot free at the start; it is taken while the person is away.
    $this->planFor($this->team, [Limit::Channels->value => 1]);
    $this->enableConnector('x', ['client_id' => 'id', 'client_secret' => 'secret-0123456789']);

    $location = $this->post('/app/channels/connect/x')->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    Channel::factory()->create(['team_id' => $this->team->id]);

    Http::fake([
        'https://api.x.com/2/oauth2/token' => Http::response(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 7200]),
        'https://api.x.com/2/users/me*' => Http::response(['data' => ['id' => '1', 'name' => 'Ada', 'username' => 'ada']]),
    ]);

    $this->get("/connect/x/callback?code=c&state={$query['state']}")
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice.type', 'error');

    expect(Channel::query()->where('platform', 'x')->count())->toBe(0);
});

it('lets a channel be reconnected even when the plan is full', function () {
    $this->planFor($this->team, [Limit::Channels->value => 1]);
    fakeBlueskyAccount($this);

    $channel = $this->channelWithTokens($this->team, 'bluesky', new TokenSet('old-access', 'old-refresh'), ['external_id' => 'did:plc:ada']);
    $channel->markReconnectRequired('token_revoked');

    connectBluesky($this, ['channel' => $channel->id])->assertSessionHasNoErrors();

    $fresh = $channel->fresh();

    // The same channel, healthy again, with new tokens.
    expect(Channel::query()->count())->toBe(1)
        ->and($fresh->status)->toBe(ChannelStatus::Active)
        ->and($fresh->status_reason)->toBeNull()
        ->and($fresh->credential->access_token)->not->toBe('old-access')
        ->and($fresh->credential->version)->toBe(2);
});

it('refuses to reconnect a channel with a different account', function () {
    fakeBlueskyAccount($this, 'did:plc:someone-else');

    $channel = $this->channelWithTokens($this->team, 'bluesky', new TokenSet('old-access', 'old-refresh'), ['external_id' => 'did:plc:ada']);

    connectBluesky($this, ['channel' => $channel->id])->assertSessionHasErrors('connect');

    expect($channel->fresh()->credential->access_token)->toBe('old-access');
});

it('does not connect the same account twice', function () {
    fakeBlueskyAccount($this);

    connectBluesky($this)->assertSessionHasNoErrors();
    connectBluesky($this)->assertSessionHasNoErrors();

    expect(Channel::query()->count())->toBe(1);
});

it('refuses a platform the superadmin has not switched on', function () {
    Http::fake();

    $this->post('/app/channels/connect/wordpress', ['site_url' => 'https://blog.example.org', 'username' => 'ada', 'app_password' => 'x'])
        ->assertSessionHasErrors('connect');

    $this->get("/connect/facebook?workspace={$this->team->slug}")
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice.type', 'error');

    Http::assertNothingSent();
    expect(Channel::query()->count())->toBe(0);
});

it('refuses a platform that is not in the plan', function () {
    $this->planFor($this->team, [TeamEntitlements::CONNECTORS => ['facebook']]);
    Http::fake();

    connectBluesky($this)->assertSessionHasErrors('entitlement');

    $this->postJson('/app/channels/connect/bluesky', ['handle' => 'ada.bsky.social', 'app_password' => SCREEN_APP_PASSWORD])
        ->assertStatus(402)
        ->assertJsonPath('code', 'connector_not_in_plan')
        ->assertJsonPath('connector', 'bluesky');

    Http::assertNothingSent();
});

it('pauses and resumes a channel', function () {
    $channel = Channel::factory()->create(['team_id' => $this->team->id]);
    $base = "/app/channels/{$channel->id}";

    $this->post("{$base}/pause")->assertRedirect();
    expect($channel->fresh()->status)->toBe(ChannelStatus::Paused)
        ->and($channel->fresh()->holdReason())->toBe('paused');

    $this->post("{$base}/resume")->assertRedirect();
    expect($channel->fresh()->status)->toBe(ChannelStatus::Active)
        ->and($channel->fresh()->holdsPublishing())->toBeFalse();
});

it('does not resume a channel that needs a reconnect', function () {
    $channel = Channel::factory()->needsReconnect()->create(['team_id' => $this->team->id]);
    $base = "/app/channels/{$channel->id}";

    $this->post("{$base}/pause");
    $this->post("{$base}/resume");

    expect($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired);
});

it('disconnects only after the channel name was typed', function () {
    fakeBlueskyAccount($this);
    $this->planFor($this->team, [Limit::Channels->value => 1]);

    $channel = $this->channelWithTokens($this->team, 'bluesky', new TokenSet('access', 'refresh'), ['name' => 'Ada Daily', 'external_id' => 'did:plc:ada']);
    $url = "/app/channels/{$channel->id}";

    $this->delete($url, ['name' => 'ada daily'])->assertSessionHasErrors('name');
    expect($channel->fresh()->disconnected_at)->toBeNull();

    $this->delete($url, ['name' => 'Ada Daily'])->assertSessionHasNoErrors();

    $fresh = $channel->fresh();

    // Soft: the row stays for history, the tokens are gone, the slot is free.
    expect($fresh->status)->toBe(ChannelStatus::Disconnected)
        ->and($fresh->disconnected_at)->not->toBeNull()
        ->and(DB::table('channel_credentials')->count())->toBe(0);

    $this->get('/app/channels')->assertInertia(fn (Assert $page) => $page->has('channels', 0)->where('limit.used', 0));

    // Connecting the same account again brings the same channel back.
    connectBluesky($this)->assertSessionHasNoErrors();

    expect(Channel::query()->count())->toBe(1)
        ->and($channel->fresh()->status)->toBe(ChannelStatus::Active)
        ->and($channel->fresh()->disconnected_at)->toBeNull();
});

it('opens a platform that needs a form from the plain connect link', function () {
    $this->get("/connect/bluesky?workspace={$this->team->slug}")
        ->assertRedirect('/app/channels?connect=bluesky');
});

it('tells Plan how many channels are connected', function () {
    $this->get('/app/plan')->assertInertia(fn (Assert $page) => $page->where('connectedChannels', 0));

    Channel::factory()->create(['team_id' => $this->team->id]);
    Channel::factory()->disconnected()->create(['team_id' => $this->team->id]);

    $this->get('/app/plan')->assertInertia(fn (Assert $page) => $page->where('connectedChannels', 1));
});
