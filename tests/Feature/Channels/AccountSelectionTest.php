<?php

use App\Actions\Channels\AccountSelection;
use App\Actions\Channels\AccountSelections;
use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\ConnectedAccount;
use App\Connectors\Runtime\PendingConnect;
use App\Connectors\Runtime\TokenSet;
use App\Enums\ChannelStatus;
use App\Enums\TeamRole;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Channels\ConnectsChannels;

uses(ConnectsChannels::class);

const FB_CREDENTIALS = ['app_id' => '1234567890', 'app_secret' => 'fb-secret-0123456789'];

/**
 * @param  list<array<string, mixed>>  $pages
 */
function fakeFacebook(array $pages, array $permissions = ['pages_show_list', 'pages_manage_posts', 'pages_read_engagement', 'business_management', 'pages_manage_engagement', 'pages_read_user_content', 'pages_manage_metadata', 'pages_messaging', 'read_insights']): void
{
    Http::fake([
        'https://graph.facebook.com/v27.0/oauth/access_token*' => Http::sequence()
            ->push(['access_token' => 'fb-short-user-token', 'token_type' => 'bearer', 'expires_in' => 5000])
            ->push(['access_token' => 'fb-long-user-token', 'token_type' => 'bearer', 'expires_in' => 5184000]),
        'https://graph.facebook.com/v27.0/me/permissions*' => Http::response(['data' => array_map(fn (string $permission) => ['permission' => $permission, 'status' => 'granted'], $permissions)]),
        'https://graph.facebook.com/v27.0/me/accounts*' => Http::response(['data' => $pages]),
        'https://graph.facebook.com/v27.0/me?*' => Http::response(['id' => '10001', 'name' => 'Ada Lovelace']),
    ]);
}

function fbPage(string $id, string $name, array $extra = []): array
{
    return [
        'id' => $id,
        'name' => $name,
        'username' => strtolower(str_replace(' ', '', $name)),
        'access_token' => "page-token-{$id}",
        'link' => "https://www.facebook.com/{$id}",
        'category' => 'Bakery',
        'tasks' => ['ADVERTISE', 'ANALYZE', 'CREATE_CONTENT', 'MESSAGING', 'MODERATE', 'MANAGE'],
        'picture' => ['data' => ['url' => "https://scontent.test/{$id}.jpg"]],
        ...$extra,
    ];
}

/**
 * Run the Facebook sign-in up to the callback and return its response.
 */
function facebookCallback($test, ?string $reconnect = null)
{
    $location = $test->post('/app/channels/connect/facebook', array_filter(['channel' => $reconnect]))->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return $test->get("/connect/facebook/callback?code=fb-code&state={$query['state']}");
}

function selectionId($response): string
{
    return basename((string) parse_url($response->headers->get('Location'), PHP_URL_PATH));
}

beforeEach(function () {
    [$this->user, $this->team] = $this->workspace();
    $this->enableConnector('facebook', FB_CREDENTIALS);
    $this->actingAs($this->user);
});

it('connects the only Page of a sign-in right away, with its own Page token', function () {
    fakeFacebook([fbPage('111', 'Corner Bakery')]);

    facebookCallback($this)
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice.type', 'success');

    $channel = Channel::query()->sole();

    expect($channel->external_id)->toBe('111')
        ->and($channel->kind)->toBe('page')
        ->and($channel->name)->toBe('Corner Bakery')
        ->and($channel->handle)->toBe('@cornerbakery')
        ->and($channel->avatar_url)->toBe('https://scontent.test/111.jpg')
        ->and($channel->scopes)->toContain('pages_manage_posts')
        ->and($channel->metadata['meta_user_id'])->toBe('10001')
        ->and($channel->credential->access_token)->toBe('page-token-111')
        // A Page token from a long-lived user token does not expire.
        ->and($channel->credential->expires_at)->toBeNull()
        ->and($channel->credential->refreshable)->toBeFalse();

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/oauth/access_token')
        && ($request['grant_type'] ?? null) === 'fb_exchange_token'
        && $request['fb_exchange_token'] === 'fb-short-user-token');

    // The Pages are read with the long-lived token, in a header, never in the address.
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/me/accounts')
        && $request->hasHeader('Authorization', 'Bearer fb-long-user-token')
        && ! str_contains($request->url(), 'fb-long-user-token')
        && $request['appsecret_proof'] === hash_hmac('sha256', 'fb-long-user-token', 'fb-secret-0123456789'));

    expect(AuditLog::query()->where('action', 'channel.connected')->where('subject_id', $channel->id)->where('actor_id', $this->user->id)->exists())->toBeTrue();
});

it('keeps several Pages on the server and sends the person to choose', function () {
    fakeFacebook([fbPage('111', 'Corner Bakery'), fbPage('222', 'Harbour Cafe'), fbPage('333', 'Night Market')]);

    $response = facebookCallback($this);
    $id = selectionId($response);

    $response->assertRedirect("/app/channels/choose/{$id}");

    expect(Channel::query()->count())->toBe(0)
        ->and(strlen($id))->toBe(40);

    // Encrypted where it waits.
    expect(Cache::get("connect:selection:{$id}"))->toBeString()->not->toContain('page-token-111');

    $this->get("/app/channels/choose/{$id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('channels/choose')
            ->where('selection.id', $id)
            ->where('selection.platform', 'facebook')
            ->where('selection.platformName', 'Facebook')
            ->has('accounts', 3)
            ->where('accounts.0', ['id' => '111', 'name' => 'Corner Bakery', 'handle' => '@cornerbakery', 'avatarUrl' => 'https://scontent.test/111.jpg', 'kind' => 'page', 'connected' => false])
            ->where('limit.used', 0))
        // Nothing secret reaches the browser.
        ->assertDontSee('page-token')
        ->assertDontSee('fb-long-user-token');
});

it('connects exactly the chosen accounts and forgets the rest', function () {
    fakeFacebook([fbPage('111', 'Corner Bakery'), fbPage('222', 'Harbour Cafe'), fbPage('333', 'Night Market')]);

    $id = selectionId(facebookCallback($this));

    $this->post("/app/channels/choose/{$id}", ['accounts' => ['111', '333']])
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice', fn (array $notice) => $notice['type'] === 'success'
            && str_contains($notice['message'], '2 channels') && str_contains($notice['message'], 'Night Market'));

    $channels = Channel::query()->orderBy('external_id')->get();

    expect($channels->pluck('external_id')->all())->toBe(['111', '333'])
        ->and($channels[0]->credential->access_token)->toBe('page-token-111')
        ->and($channels[1]->credential->access_token)->toBe('page-token-333')
        ->and($channels[1]->status)->toBe(ChannelStatus::Active)
        ->and($channels[1]->connected_by)->toBe($this->user->id)
        ->and($channels[1]->connector_app_id)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'channel.connected')->count())->toBe(2);

    // One use: the stored tokens are gone.
    expect(Cache::get("connect:selection:{$id}"))->toBeNull();

    $this->get("/app/channels/choose/{$id}")
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice.type', 'error');
});

it('refuses an account that the sign-in did not return', function () {
    fakeFacebook([fbPage('111', 'Corner Bakery'), fbPage('222', 'Harbour Cafe')]);

    $id = selectionId(facebookCallback($this));

    $this->from("/app/channels/choose/{$id}")
        ->post("/app/channels/choose/{$id}", ['accounts' => ['111', '999']])
        ->assertRedirect("/app/channels/choose/{$id}")
        ->assertSessionHasErrors('accounts');

    // All or nothing, and the list is still there to choose from again.
    expect(Channel::query()->count())->toBe(0)
        ->and(Cache::get("connect:selection:{$id}"))->not->toBeNull();
});

it('needs at least one account', function () {
    fakeFacebook([fbPage('111', 'Corner Bakery'), fbPage('222', 'Harbour Cafe')]);

    $id = selectionId(facebookCallback($this));

    $this->post("/app/channels/choose/{$id}", ['accounts' => []])->assertSessionHasErrors('accounts');

    expect(Channel::query()->count())->toBe(0);
});

it('shows the remaining channel limit and connects nothing when the choice does not fit', function () {
    $this->planFor($this->team, ['channels.max' => 3]);
    Channel::factory()->create(['team_id' => $this->team->id]);

    fakeFacebook([fbPage('111', 'Corner Bakery'), fbPage('222', 'Harbour Cafe'), fbPage('333', 'Night Market')]);

    $id = selectionId(facebookCallback($this));

    $this->get("/app/channels/choose/{$id}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('limit.used', 1)->where('limit.allowed', 3)->where('limit.remaining', 2));

    $this->post("/app/channels/choose/{$id}", ['accounts' => ['111', '222', '333']])
        ->assertSessionHasErrors('accounts');

    expect(Channel::query()->where('platform', 'facebook')->count())->toBe(0);

    $this->post("/app/channels/choose/{$id}", ['accounts' => ['111', '222']])
        ->assertSessionHasNoErrors();

    expect(Channel::query()->where('platform', 'facebook')->count())->toBe(2);
});

it('marks accounts that are already connected and reconnects them without using a slot', function () {
    $this->planFor($this->team, ['channels.max' => 2]);

    $existing = $this->channelWithTokens($this->team, 'facebook', new TokenSet('old-page-token'), ['external_id' => '111', 'kind' => 'page', 'name' => 'Corner Bakery']);

    fakeFacebook([fbPage('111', 'Corner Bakery'), fbPage('222', 'Harbour Cafe')]);

    $id = selectionId(facebookCallback($this));

    $this->get("/app/channels/choose/{$id}")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('accounts.0.connected', true)
            ->where('accounts.1.connected', false)
            ->where('limit.remaining', 1));

    $this->post("/app/channels/choose/{$id}", ['accounts' => ['111', '222']])->assertSessionHasNoErrors();

    expect(Channel::query()->count())->toBe(2)
        ->and($existing->fresh()->credential->access_token)->toBe('page-token-111')
        ->and(AuditLog::query()->where('action', 'channel.reconnected')->where('subject_id', $existing->id)->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'channel.connected')->count())->toBe(1);
});

it('skips the choice when reconnecting and takes the same Page', function () {
    $channel = $this->channelWithTokens($this->team, 'facebook', new TokenSet('old-page-token'), [
        'external_id' => '222', 'kind' => 'page', 'name' => 'Harbour Cafe', 'status' => ChannelStatus::ReconnectRequired, 'status_reason' => 'token_revoked',
    ]);

    fakeFacebook([fbPage('111', 'Corner Bakery'), fbPage('222', 'Harbour Cafe'), fbPage('333', 'Night Market')]);

    facebookCallback($this, $channel->id)
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice', fn (array $notice) => $notice['type'] === 'success' && str_contains($notice['message'], 'reconnected'));

    expect(Channel::query()->count())->toBe(1)
        ->and($channel->fresh()->status)->toBe(ChannelStatus::Active)
        ->and($channel->fresh()->credential->access_token)->toBe('page-token-222')
        ->and(AuditLog::query()->where('action', 'channel.reconnected')->where('subject_id', $channel->id)->exists())->toBeTrue();
});

it('refuses a reconnect when the sign-in does not include the channel\'s account', function () {
    $channel = $this->channelWithTokens($this->team, 'facebook', new TokenSet('old-page-token'), ['external_id' => '999', 'kind' => 'page']);

    fakeFacebook([fbPage('111', 'Corner Bakery'), fbPage('222', 'Harbour Cafe')]);

    facebookCallback($this, $channel->id)
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice', fn (array $notice) => $notice['type'] === 'error' && str_contains($notice['message'], 'different Facebook account'));

    expect($channel->fresh()->credential->access_token)->toBe('old-page-token')
        ->and(Channel::query()->count())->toBe(1);
});

it('does not show a selection to another user or in another workspace', function () {
    fakeFacebook([fbPage('111', 'Corner Bakery'), fbPage('222', 'Harbour Cafe')]);

    $id = selectionId(facebookCallback($this));

    // Another admin of the same workspace.
    $other = User::factory()->create();
    $this->team->members()->attach($other, ['role' => TeamRole::Admin->value]);
    $other->switchTeam($this->team);

    $this->actingAs($other->fresh())
        ->post("/app/channels/choose/{$id}", ['accounts' => ['111']])
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice.type', 'error');

    // The same user, in another workspace of theirs.
    [, $elsewhere] = $this->workspace();
    $elsewhere->members()->attach($this->user, ['role' => TeamRole::Owner->value]);

    $this->actingAs($this->user)
        ->post("/app/channels/choose/{$id}?workspace={$elsewhere->slug}", ['accounts' => ['111']])
        ->assertRedirect('/app/channels');

    expect(Channel::query()->count())->toBe(0);
});

it('expires a selection after fifteen minutes', function () {
    fakeFacebook([fbPage('111', 'Corner Bakery'), fbPage('222', 'Harbour Cafe')]);

    $id = selectionId(facebookCallback($this));

    $this->travel(AccountSelection::TTL_MINUTES + 1)->minutes();

    $this->post("/app/channels/choose/{$id}", ['accounts' => ['111']])
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice.type', 'error');

    expect(Channel::query()->count())->toBe(0);
});

it('checks the permission again when the choice arrives', function () {
    fakeFacebook([fbPage('111', 'Corner Bakery'), fbPage('222', 'Harbour Cafe')]);

    $id = selectionId(facebookCallback($this));

    $this->team->members()->updateExistingPivot($this->user->id, ['role' => 'viewer']);

    $this->get("/app/channels/choose/{$id}")->assertForbidden();
    $this->post("/app/channels/choose/{$id}", ['accounts' => ['111']])->assertForbidden();

    expect(Channel::query()->count())->toBe(0);
});

it('drops the stored accounts when the person cancels', function () {
    fakeFacebook([fbPage('111', 'Corner Bakery'), fbPage('222', 'Harbour Cafe')]);

    $id = selectionId(facebookCallback($this));

    $this->delete("/app/channels/choose/{$id}")->assertRedirect('/app/channels');

    expect(Cache::get("connect:selection:{$id}"))->toBeNull()
        ->and(Channel::query()->count())->toBe(0);
});

it('is a plain "expired" for an ID that is not a selection', function () {
    $this->get('/app/channels/choose/not-a-real-id')
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice.type', 'error');
});

it('leaves out Pages the person cannot publish to and says so when none is left', function () {
    fakeFacebook([
        fbPage('111', 'Corner Bakery', ['tasks' => ['ANALYZE', 'ADVERTISE']]),
        fbPage('222', 'Harbour Cafe', ['access_token' => null]),
    ]);

    facebookCallback($this)
        ->assertSessionHas('channelNotice', fn (array $notice) => $notice['type'] === 'error' && str_contains($notice['message'], 'no Page you can publish to'));

    expect(Channel::query()->count())->toBe(0);
});

it('saves nothing when a permission publishing needs was not granted', function () {
    fakeFacebook([fbPage('111', 'Corner Bakery'), fbPage('222', 'Harbour Cafe')], ['pages_show_list', 'pages_read_engagement']);

    facebookCallback($this)
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice', fn (array $notice) => $notice['type'] === 'error' && str_contains($notice['message'], 'permission'));

    expect(Channel::query()->count())->toBe(0);
});

it('round-trips a stored selection with its tokens and nothing else', function () {
    $selection = app(AccountSelections::class)->put($this->team, $this->user, new PendingConnect(
        platform: 'facebook',
        state: 'state-1',
        teamId: $this->team->id,
        userId: $this->user->id,
        expiresAt: CarbonImmutable::now()->addMinutes(15),
        appId: 'app-1',
    ), [new ConnectedAccount(
        new ChannelProfile('111', 'Corner Bakery', '@corner', 'https://a.test/1.jpg', 'https://facebook.com/111', ['category' => 'Bakery']),
        new TokenSet('access', 'refresh', CarbonImmutable::now()->addHour()->startOfSecond(), extra: ['k' => 'v'], refreshable: true),
        'page',
        ['pages_manage_posts'],
    )]);

    $found = app(AccountSelections::class)->find($selection->id, $this->team, $this->user);

    expect($found)->not->toBeNull()
        ->and($found->state)->toBe('state-1')
        ->and($found->appId)->toBe('app-1')
        ->and($found->accounts[0]->profile->metadata)->toBe(['category' => 'Bakery'])
        ->and($found->accounts[0]->tokens->refreshToken)->toBe('refresh')
        ->and($found->accounts[0]->tokens->extra)->toBe(['k' => 'v'])
        ->and($found->accounts[0]->tokens->refreshable)->toBeTrue()
        ->and($found->accounts[0]->tokens->expiresAt->equalTo($selection->accounts[0]->tokens->expiresAt))->toBeTrue()
        ->and($found->accounts[0]->scopes)->toBe(['pages_manage_posts'])
        ->and(app(AccountSelections::class)->find($selection->id, $this->team, User::factory()->create()))->toBeNull();
});

it('records pausing, resuming, disconnecting and a needed reconnect', function () {
    $channel = $this->channelWithTokens($this->team, 'facebook', new TokenSet('page-token'), ['external_id' => '111', 'kind' => 'page', 'name' => 'Corner Bakery']);

    $this->post("/app/channels/{$channel->id}/pause");
    $this->post("/app/channels/{$channel->id}/resume");

    $channel->fresh()->markReconnectRequired('token_revoked');
    $channel->fresh()->markReconnectRequired('token_revoked');

    $this->delete("/app/channels/{$channel->id}", ['name' => 'Corner Bakery']);

    $actions = AuditLog::query()->where('subject_id', $channel->id)->orderBy('id')->pluck('action')->all();

    // The second "needs reconnect" of the same incident is not recorded again.
    expect($actions)->toBe(['channel.paused', 'channel.resumed', 'channel.reconnect_required', 'channel.disconnected'])
        ->and(AuditLog::query()->where('action', 'channel.paused')->value('actor_id'))->toBe($this->user->id)
        ->and(AuditLog::query()->where('action', 'channel.reconnect_required')->value('actor_id'))->toBeNull();
});
