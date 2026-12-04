<?php

use App\Connectors\ConnectorCatalog;
use App\Connectors\Contracts\Publisher;
use App\Connectors\OAuth\OAuth2Connector;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\PendingConnect;
use App\Enums\ChannelStatus;
use App\Models\Channel;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Channels\ConnectsChannels;

uses(ConnectsChannels::class);

const X_CREDENTIALS = ['client_id' => 'x-client-id', 'client_secret' => 'x-client-secret-0123456789'];

/**
 * The query of a redirect's Location, as an array.
 *
 * @return array<string, string>
 */
function locationQuery(string $location): array
{
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return $query;
}

function fakeX(array $token = []): void
{
    Http::fake([
        'https://api.x.com/2/oauth2/token' => Http::response([
            'token_type' => 'bearer',
            'access_token' => 'x-access-token-AAAA',
            'refresh_token' => 'x-refresh-token-BBBB',
            'expires_in' => 7200,
            'scope' => 'tweet.read tweet.write users.read media.write offline.access like.write',
            ...$token,
        ]),
        'https://api.x.com/2/users/me*' => Http::response(['data' => [
            'id' => '2244994945',
            'name' => 'Ada Lovelace',
            'username' => 'ada',
            'profile_image_url' => 'https://pbs.twimg.com/profile_images/1/ada.jpg',
        ]]),
    ]);
}

beforeEach(function () {
    [$this->user, $this->team] = $this->workspace();
    $this->enableConnector('x', X_CREDENTIALS);
    $this->actingAs($this->user);
});

it('has a connector for every platform in the catalog', function () {
    $registry = app(ConnectorRegistry::class);

    expect($registry->platforms())->toBe(app(ConnectorCatalog::class)->platforms());

    foreach ($registry->platforms() as $platform) {
        expect($registry->get($platform)->manifest()->platform())->toBe($platform);
    }
});

it('only offers a publisher for connectors that can publish and are switched on', function () {
    $this->enableConnector('bluesky');
    $this->enableConnector('mastodon', [], ['publish_enabled' => false]);

    $registry = app(ConnectorRegistry::class);

    expect($registry->publisher('bluesky'))->toBeInstanceOf(Publisher::class)
        ->and($registry->publisher('mastodon'))->toBeNull()   // publishing switched off
        ->and($registry->publisher('x'))->toBeInstanceOf(Publisher::class) // switched on in beforeEach
        ->and($registry->publisher('wordpress'))->toBeNull(); // not enabled
});

it('sends the browser to the platform with state and a PKCE challenge', function () {
    $response = $this->post('/app/channels/connect/x')->assertRedirect();

    $location = $response->headers->get('Location');
    $query = locationQuery($location);
    $pending = PendingConnect::fromArray(session('connect.x'));

    expect($location)->toStartWith('https://x.com/i/oauth2/authorize?')
        ->and($query['response_type'])->toBe('code')
        ->and($query['client_id'])->toBe('x-client-id')
        ->and($query['redirect_uri'])->toBe(url('/connect/x/callback'))
        ->and(explode(' ', $query['scope']))->toContain('tweet.write', 'offline.access')
        ->and($query['code_challenge_method'])->toBe('S256')
        ->and(strlen($query['state']))->toBeGreaterThanOrEqual(40);

    // The state and the verifier stay on the server, bound to this session, workspace and user.
    expect($pending->state)->toBe($query['state'])
        ->and($pending->teamId)->toBe($this->team->id)
        ->and($pending->userId)->toBe($this->user->id)
        ->and($query['code_challenge'])->toBe(OAuth2Connector::pkceChallenge($pending->pending['code_verifier']))
        ->and($location)->not->toContain($pending->pending['code_verifier'])
        ->and($location)->not->toContain('x-client-secret');
});

it('answers an Inertia request with a location visit', function () {
    $this->post('/app/channels/connect/x', [], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location');
});

it('starts the same redirect from the plain link', function () {
    $response = $this->get("/connect/x?workspace={$this->team->slug}")->assertRedirect();

    expect($response->headers->get('Location'))->toStartWith('https://x.com/i/oauth2/authorize?')
        ->and(session('connect.x.team_id'))->toBe($this->team->id);
});

it('only asks for the scopes of capabilities that are switched on', function () {
    $this->enableConnector('x', X_CREDENTIALS, ['inbox_enabled' => false]);

    $query = locationQuery($this->post('/app/channels/connect/x')->headers->get('Location'));

    expect(explode(' ', $query['scope']))->not->toContain('like.write')->toContain('tweet.write');
});

it('connects the account when the callback matches the session', function () {
    fakeX();

    $state = locationQuery($this->post('/app/channels/connect/x')->headers->get('Location'))['state'];
    $verifier = session('connect.x.pending.code_verifier');

    $this->get("/connect/x/callback?code=auth-code-1&state={$state}")
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice.type', 'success');

    $channel = Channel::query()->sole();

    expect($channel->team_id)->toBe($this->team->id)
        ->and($channel->platform)->toBe('x')
        ->and($channel->external_id)->toBe('2244994945')
        ->and($channel->name)->toBe('Ada Lovelace')
        ->and($channel->handle)->toBe('@ada')
        ->and($channel->status)->toBe(ChannelStatus::Active)
        ->and($channel->connected_by)->toBe($this->user->id)
        ->and($channel->scopes)->toContain('tweet.write')
        ->and($channel->connector_app_id)->not->toBeNull()
        ->and($channel->credential->access_token)->toBe('x-access-token-AAAA')
        ->and($channel->credential->refresh_token)->toBe('x-refresh-token-BBBB')
        ->and($channel->credential->refreshable)->toBeTrue()
        ->and($channel->credential->next_refresh_at->isBefore($channel->credential->expires_at))->toBeTrue();

    // Encrypted at rest.
    expect($this->rawCredential($channel, 'access_token'))->not->toContain('x-access-token-AAAA')
        ->and($this->rawCredential($channel, 'refresh_token'))->not->toContain('x-refresh-token-BBBB');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.x.com/2/oauth2/token'
        && $request['grant_type'] === 'authorization_code'
        && $request['code'] === 'auth-code-1'
        && $request['code_verifier'] === $verifier
        && $request['redirect_uri'] === url('/connect/x/callback')
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('x-client-id:x-client-secret-0123456789')));

    // The state is single use.
    expect(session('connect.x'))->toBeNull();
});

it('rejects a callback whose state does not match', function () {
    fakeX();

    $this->post('/app/channels/connect/x');

    $this->get('/connect/x/callback?code=auth-code-1&state=forged-state')
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice.type', 'error');

    expect(Channel::query()->count())->toBe(0)
        ->and(session('connect.x'))->toBeNull();

    Http::assertNothingSent();
});

it('rejects a callback without a started connect in this session', function () {
    fakeX();

    $this->get('/connect/x/callback?code=auth-code-1&state=anything')
        ->assertSessionHas('channelNotice.type', 'error');

    expect(Channel::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('rejects a callback for a connect another user started', function () {
    fakeX();

    $state = locationQuery($this->post('/app/channels/connect/x')->headers->get('Location'))['state'];

    // Same session, different signed-in user.
    $this->actingAs(User::factory()->create())
        ->get("/connect/x/callback?code=auth-code-1&state={$state}")
        ->assertSessionHas('channelNotice.type', 'error');

    expect(Channel::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('rejects a callback that comes back too late', function () {
    fakeX();

    $state = locationQuery($this->post('/app/channels/connect/x')->headers->get('Location'))['state'];

    $this->travel(PendingConnect::TTL_MINUTES + 1)->minutes();

    $this->get("/connect/x/callback?code=auth-code-1&state={$state}")
        ->assertSessionHas('channelNotice.type', 'error');

    expect(Channel::query()->count())->toBe(0);
});

it('checks the permission again when the callback arrives', function () {
    fakeX();

    $state = locationQuery($this->post('/app/channels/connect/x')->headers->get('Location'))['state'];

    $this->team->members()->updateExistingPivot($this->user->id, ['role' => 'viewer']);

    $this->get("/connect/x/callback?code=auth-code-1&state={$state}")->assertForbidden();

    expect(Channel::query()->count())->toBe(0);
});

it('says so when the person cancels on the platform', function () {
    fakeX();

    $state = locationQuery($this->post('/app/channels/connect/x')->headers->get('Location'))['state'];

    $this->get("/connect/x/callback?error=access_denied&state={$state}")
        ->assertSessionHas('channelNotice', fn (array $notice) => $notice['type'] === 'error'
            && str_contains($notice['message'], 'cancelled')
            && $notice['platform'] === 'x');

    expect(Channel::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('saves nothing when a permission needed for publishing was not granted', function () {
    fakeX(['scope' => 'tweet.read users.read offline.access']);

    $state = locationQuery($this->post('/app/channels/connect/x')->headers->get('Location'))['state'];

    $this->get("/connect/x/callback?code=auth-code-1&state={$state}")
        ->assertSessionHas('channelNotice', fn (array $notice) => $notice['type'] === 'error'
            && str_contains($notice['message'], 'permission'));

    expect(Channel::query()->count())->toBe(0);
});

it('saves nothing when the platform rejects the code', function () {
    Http::fake(['https://api.x.com/2/oauth2/token' => Http::response(['error' => 'invalid_request', 'error_description' => 'Value passed for the authorization code was invalid.'], 400)]);

    $state = locationQuery($this->post('/app/channels/connect/x')->headers->get('Location'))['state'];

    $this->get("/connect/x/callback?code=bad&state={$state}")
        ->assertSessionHas('channelNotice.type', 'error');

    expect(Channel::query()->count())->toBe(0);
});

it('builds a well formed authorize address for every OAuth platform', function (string $platform, array $credentials, string $authorize, string $clientParam, string $clientId, string $scope) {
    $this->enableConnector($platform, $credentials);

    $location = $this->post("/app/channels/connect/{$platform}")->assertRedirect()->headers->get('Location');
    $query = locationQuery($location);

    expect($location)->toStartWith($authorize.'?')
        ->and($query[$clientParam])->toBe($clientId)
        ->and($query['response_type'])->toBe('code')
        ->and($query['redirect_uri'])->toBe(url("/connect/{$platform}/callback"))
        ->and($query['state'])->toBe(session("connect.{$platform}.state"))
        ->and($query['scope'])->toContain($scope);

    foreach ($credentials as $value) {
        if (str_contains($value, 'secret')) {
            expect($location)->not->toContain($value);
        }
    }
})->with([
    'facebook' => ['facebook', ['app_id' => 'fb-id', 'app_secret' => 'fb-secret-0123'], 'https://www.facebook.com/v27.0/dialog/oauth', 'client_id', 'fb-id', 'pages_manage_posts'],
    'instagram' => ['instagram', ['app_id' => 'ig-id', 'app_secret' => 'ig-secret-0123'], 'https://www.instagram.com/oauth/authorize', 'client_id', 'ig-id', 'instagram_business_content_publish'],
    'threads' => ['threads', ['app_id' => 'th-id', 'app_secret' => 'th-secret-0123'], 'https://threads.com/oauth/authorize', 'client_id', 'th-id', 'threads_content_publish'],
    'tiktok' => ['tiktok', ['client_key' => 'tt-key', 'client_secret' => 'tt-secret-0123'], 'https://www.tiktok.com/v2/auth/authorize/', 'client_key', 'tt-key', 'video.publish'],
    'pinterest' => ['pinterest', ['app_id' => 'pin-id', 'app_secret' => 'pin-secret-0123'], 'https://www.pinterest.com/oauth/', 'client_id', 'pin-id', 'pins:write'],
    'linkedin' => ['linkedin', ['client_id' => 'li-id', 'client_secret' => 'li-secret-0123'], 'https://www.linkedin.com/oauth/v2/authorization', 'client_id', 'li-id', 'w_member_social'],
    'youtube' => ['youtube', ['client_id' => 'yt-id', 'client_secret' => 'yt-secret-0123'], 'https://accounts.google.com/o/oauth2/v2/auth', 'client_id', 'yt-id', 'youtube.upload'],
    'google_business' => ['google_business', ['client_id' => 'gb-id', 'client_secret' => 'gb-secret-0123'], 'https://accounts.google.com/o/oauth2/v2/auth', 'client_id', 'gb-id', 'business.manage'],
    'tumblr' => ['tumblr', ['consumer_key' => 'tu-key', 'consumer_secret' => 'tu-secret-0123'], 'https://www.tumblr.com/oauth2/authorize', 'client_id', 'tu-key', 'write'],
]);

it('asks Google for offline access so a refresh token is issued', function () {
    $this->enableConnector('youtube', ['client_id' => 'yt-id', 'client_secret' => 'yt-secret-0123']);

    $query = locationQuery($this->post('/app/channels/connect/youtube')->headers->get('Location'));

    expect($query['access_type'])->toBe('offline')->and($query['prompt'])->toBe('consent');
});

it('swaps the Threads code for a long-lived token and reads the profile', function () {
    $this->enableConnector('threads', ['app_id' => 'th-id', 'app_secret' => 'th-secret-0123']);

    Http::fake([
        'https://graph.threads.net/oauth/access_token' => Http::response(['access_token' => 'short-lived', 'user_id' => 17841400000000000]),
        'https://graph.threads.net/access_token*' => Http::response(['access_token' => 'long-lived-token', 'token_type' => 'bearer', 'expires_in' => 5184000]),
        'https://graph.threads.net/v1.0/me*' => Http::response(['id' => '17841400000000000', 'username' => 'ada', 'name' => 'Ada']),
    ]);

    $state = locationQuery($this->post('/app/channels/connect/threads')->headers->get('Location'))['state'];

    $this->get("/connect/threads/callback?code=th-code&state={$state}")->assertSessionHas('channelNotice.type', 'success');

    $channel = Channel::query()->sole();

    expect($channel->handle)->toBe('@ada')
        ->and($channel->credential->access_token)->toBe('long-lived-token')
        ->and($channel->credential->refreshable)->toBeTrue()
        ->and((int) round(now()->diffInDays($channel->credential->expires_at)))->toBe(60)
        ->and((int) round(now()->diffInDays($channel->credential->next_refresh_at)))->toBe(53);

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://graph.threads.net/access_token')
        && $request['grant_type'] === 'th_exchange_token');
});

it('is a 404 for a platform that does not exist', function () {
    $this->post('/app/channels/connect/myspace')->assertNotFound();
    $this->get('/connect/myspace')->assertNotFound();
    $this->get('/connect/myspace/callback?code=1&state=2')->assertNotFound();
});

it('needs a signed-in user', function () {
    auth()->logout();

    $this->get('/connect/x')->assertRedirect('/login');
    $this->get('/connect/x/callback?code=1&state=2')->assertRedirect('/login');
});
