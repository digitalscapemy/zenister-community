<?php

use App\Actions\Channels\CheckChannelHealth;
use App\Actions\Channels\DisconnectChannel;
use App\Actions\Engine\RefreshChannelToken;
use App\Connectors\Bluesky\BlueskyConnector;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Enums\ChannelStatus;
use App\Models\Channel;
use App\Support\SafeHttp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Channels\ConnectsChannels;

uses(ConnectsChannels::class);

const BSKY_DID = 'did:plc:ewvi7nxzyoun6zhxrhs64oiz';
const BSKY_APP_PASSWORD = 'abcd-efgh-ijkl-mnop';

beforeEach(function () {
    // Times are compared to the second below.
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->enableConnector('bluesky');
    $this->fakeDns();
    $this->actingAs($this->user);

    $this->access = $this->fakeJwt(now()->addHours(2)->getTimestamp(), BSKY_DID);
    $this->refresh = $this->fakeJwt(now()->addDays(60)->getTimestamp(), BSKY_DID);
});

afterEach(fn () => SafeHttp::resolveUsing(null));

function blueskyChannel($test, array $attributes = [], ?TokenSet $tokens = null): Channel
{
    return $test->channelWithTokens($test->team, 'bluesky', $tokens ?? new TokenSet(
        accessToken: $test->access,
        refreshToken: $test->refresh,
        expiresAt: CarbonImmutable::now()->addHours(2),
        refreshable: true,
        refreshAt: CarbonImmutable::now()->addDay(),
    ), [
        'external_id' => BSKY_DID,
        'handle' => '@ada.bsky.social',
        'metadata' => ['service' => 'https://morel.us-east.host.bsky.network'],
        ...$attributes,
    ]);
}

it('connects with a handle and an app password', function () {
    Http::fake([
        'https://bsky.social/xrpc/com.atproto.server.createSession' => Http::response([
            'did' => BSKY_DID,
            'handle' => 'ada.bsky.social',
            'accessJwt' => $this->access,
            'refreshJwt' => $this->refresh,
            'didDoc' => ['service' => [['id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => 'https://morel.us-east.host.bsky.network']]],
        ]),
        'https://morel.us-east.host.bsky.network/xrpc/app.bsky.actor.getProfile*' => Http::response([
            'did' => BSKY_DID,
            'handle' => 'ada.bsky.social',
            'displayName' => 'Ada Lovelace',
            'avatar' => 'https://cdn.bsky.app/img/avatar/plain/ada.jpg',
        ]),
    ]);

    $this->post('/app/channels/connect/bluesky', [
        'handle' => '@Ada.bsky.social ',
        'app_password' => BSKY_APP_PASSWORD,
    ])->assertRedirect('/app/channels')->assertSessionHasNoErrors();

    $channel = Channel::query()->sole();

    expect($channel->platform)->toBe('bluesky')
        ->and($channel->external_id)->toBe(BSKY_DID)
        ->and($channel->name)->toBe('Ada Lovelace')
        ->and($channel->handle)->toBe('@ada.bsky.social')
        ->and($channel->avatar_url)->toBe('https://cdn.bsky.app/img/avatar/plain/ada.jpg')
        ->and($channel->profile_url)->toBe('https://bsky.app/profile/ada.bsky.social')
        ->and($channel->metadata['service'])->toBe('https://morel.us-east.host.bsky.network')
        ->and($channel->status)->toBe(ChannelStatus::Active)
        ->and($channel->last_health_check_at)->not->toBeNull()
        ->and($channel->credential->access_token)->toBe($this->access)
        ->and($channel->credential->refresh_token)->toBe($this->refresh)
        ->and($channel->credential->refreshable)->toBeTrue()
        ->and($channel->credential->expires_at->getTimestamp())->toBe(now()->addHours(2)->getTimestamp());

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'createSession')
        && $request['identifier'] === 'ada.bsky.social'
        && $request['password'] === BSKY_APP_PASSWORD);
});

it('stores the tokens encrypted and never the app password', function () {
    $channel = blueskyChannel($this);

    $row = (array) DB::table('channel_credentials')->where('channel_id', $channel->id)->first();

    expect($row['access_token'])->not->toBe($this->access)->not->toContain($this->access)
        ->and($row['refresh_token'])->not->toContain($this->refresh)
        ->and(decrypt($row['access_token'], false))->toBe($this->access)
        ->and(json_encode($row))->not->toContain(BSKY_APP_PASSWORD)
        // The model hides the secrets when it is serialised.
        ->and($channel->credential->toArray())->not->toHaveKeys(['access_token', 'refresh_token', 'extra']);
});

it('puts a wrong handle or password next to the field', function () {
    Http::fake(['*' => Http::response(['error' => 'AuthenticationRequired', 'message' => 'Invalid identifier or password'], 401)]);

    $this->post('/app/channels/connect/bluesky', ['handle' => 'ada.bsky.social', 'app_password' => BSKY_APP_PASSWORD])
        ->assertSessionHasErrors('app_password');

    expect(Channel::query()->count())->toBe(0);
});

it('refuses an account password without sending it anywhere', function () {
    Http::fake();

    $this->post('/app/channels/connect/bluesky', ['handle' => 'ada.bsky.social', 'app_password' => 'MyRealPassword123!'])
        ->assertSessionHasErrors('app_password');

    Http::assertNothingSent();
});

it('validates the form and never flashes the password into the session', function () {
    $this->post('/app/channels/connect/bluesky', ['handle' => '', 'app_password' => BSKY_APP_PASSWORD])
        ->assertSessionHasErrors('handle');

    expect(session()->getOldInput())->toBe([]);

    $this->post('/app/channels/connect/bluesky', ['handle' => 'not a handle', 'app_password' => BSKY_APP_PASSWORD])
        ->assertSessionHasErrors('handle');
});

it('refuses a hosting provider on a private network', function () {
    Http::fake();
    $this->fakeDns(['pds.evil.example.org' => ['10.0.0.8']]);

    $this->post('/app/channels/connect/bluesky', [
        'handle' => 'ada.evil.example.org',
        'app_password' => BSKY_APP_PASSWORD,
        'service' => 'https://pds.evil.example.org',
    ])->assertSessionHasErrors('service');

    Http::assertNothingSent();
    expect(Channel::query()->count())->toBe(0);
});

it('refreshes the session and rotates both tokens', function () {
    $channel = blueskyChannel($this, tokens: new TokenSet(
        accessToken: $this->access,
        refreshToken: $this->refresh,
        expiresAt: CarbonImmutable::now()->subMinute(),
        refreshable: true,
        refreshAt: CarbonImmutable::now()->subMinute(),
    ));

    $newAccess = $this->fakeJwt(now()->addHours(2)->getTimestamp(), BSKY_DID).'new';
    $newRefresh = $this->fakeJwt(now()->addDays(60)->getTimestamp(), BSKY_DID).'new';

    Http::fake(['*/xrpc/com.atproto.server.refreshSession' => Http::response([
        'did' => BSKY_DID, 'handle' => 'ada.bsky.social', 'accessJwt' => $newAccess, 'refreshJwt' => $newRefresh,
    ])]);

    expect(app(RefreshChannelToken::class)->handle($channel))->toBe(RefreshChannelToken::REFRESHED);

    $credential = $channel->credential()->first();

    expect($credential->access_token)->toBe($newAccess)
        ->and($credential->refresh_token)->toBe($newRefresh)
        ->and($credential->version)->toBe(2)
        ->and($credential->refresh_failures)->toBe(0)
        ->and($credential->last_refreshed_at)->not->toBeNull()
        ->and($credential->next_refresh_at->isFuture())->toBeTrue()
        ->and($channel->fresh()->status)->toBe(ChannelStatus::Active);

    // The refresh token, not the access token, authorises the refresh.
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', "Bearer {$this->refresh}")
        && $request->url() === 'https://morel.us-east.host.bsky.network/xrpc/com.atproto.server.refreshSession');
});

it('needs a reconnect when the session cannot be refreshed any more', function () {
    $channel = blueskyChannel($this, tokens: new TokenSet($this->access, $this->refresh, CarbonImmutable::now()->subMinute(), refreshable: true, refreshAt: CarbonImmutable::now()->subMinute()));

    Http::fake(['*' => Http::response(['error' => 'ExpiredToken', 'message' => 'Token has been revoked'], 400)]);

    expect(app(RefreshChannelToken::class)->handle($channel))->toBe(RefreshChannelToken::RECONNECT_REQUIRED);

    $channel->refresh();

    expect($channel->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($channel->status_reason)->toBe('token_revoked')
        ->and($channel->holdsPublishing())->toBeTrue()
        ->and($channel->credential->next_refresh_at)->toBeNull();
});

it('stays connected when the refresh fails for a temporary reason', function (int $status) {
    $channel = blueskyChannel($this, tokens: new TokenSet($this->access, $this->refresh, CarbonImmutable::now()->subMinute(), refreshable: true, refreshAt: CarbonImmutable::now()->subMinute()));

    Http::fake(['*' => Http::response(['error' => 'UpstreamFailure'], $status, ['Retry-After' => '120'])]);

    expect(app(RefreshChannelToken::class)->handle($channel))->toBe(RefreshChannelToken::RETRY_LATER);

    $credential = $channel->credential()->first();

    expect($channel->fresh()->status)->toBe(ChannelStatus::Active)
        ->and($credential->refresh_failures)->toBe(1)
        ->and($credential->last_refresh_error)->not->toBeNull()
        ->and($credential->next_refresh_at->isFuture())->toBeTrue()
        ->and($credential->refresh_token)->toBe($this->refresh);
})->with([502, 503, 429]);

it('reads the live profile as the health check', function () {
    $channel = blueskyChannel($this, ['name' => 'Old name']);

    Http::fake(['*/xrpc/app.bsky.actor.getProfile*' => Http::response(['did' => BSKY_DID, 'handle' => 'ada.bsky.social', 'displayName' => 'Ada, Countess'])]);

    expect(app(CheckChannelHealth::class)->handle($channel))->toBeNull();

    $channel->refresh();

    expect($channel->name)->toBe('Ada, Countess')
        ->and($channel->last_health_error)->toBeNull()
        ->and($channel->consecutive_failures)->toBe(0);
});

it('needs a reconnect when the health check finds the session revoked', function () {
    $channel = blueskyChannel($this);

    Http::fake(['*' => Http::response(['error' => 'ExpiredToken', 'message' => 'Token has been revoked'], 400)]);

    expect(app(CheckChannelHealth::class)->handle($channel))->not->toBeNull();
    expect($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired);
});

it('ends the session on disconnect and deletes the tokens', function () {
    $channel = blueskyChannel($this);

    Http::fake(['*/xrpc/com.atproto.server.deleteSession' => Http::response('', 200)]);

    app(DisconnectChannel::class)->handle($channel);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'deleteSession') && $request->hasHeader('Authorization', "Bearer {$this->refresh}"));

    expect(DB::table('channel_credentials')->count())->toBe(0)
        ->and($channel->fresh()->status)->toBe(ChannelStatus::Disconnected)
        ->and($channel->fresh()->disconnected_at)->not->toBeNull();
});

it('still disconnects when the platform does not answer', function () {
    $channel = blueskyChannel($this);

    Http::fake(['*' => Http::response('', 503)]);

    app(DisconnectChannel::class)->handle($channel);

    expect(DB::table('channel_credentials')->count())->toBe(0);
});

it('publishes a text post with link facets', function () {
    $channel = blueskyChannel($this);
    $connector = app(BlueskyConnector::class);
    $request = new PublishRequest('pt_1', 'Héllo → https://zenister.ai/blog, read it.');

    Http::fake(['*/xrpc/com.atproto.repo.createRecord' => Http::response([
        'uri' => 'at://'.BSKY_DID.'/app.bsky.feed.post/3lbxyz',
        'cid' => 'bafyreib2rxk3rybk',
    ])]);

    $plan = $connector->plan($request);

    expect($plan->steps)->toHaveCount(1)
        ->and($plan->steps[0]->repeatable)->toBeFalse()
        ->and($connector->plan($request)->steps[0]->key)->toBe($plan->steps[0]->key);

    $result = $connector->run($plan->steps[0], $request, app(ChannelContexts::class)->for($channel), new Checkpoint);

    expect($result->status)->toBe(StepResult::PUBLISHED)
        ->and($result->externalId)->toBe('at://'.BSKY_DID.'/app.bsky.feed.post/3lbxyz')
        ->and($result->url)->toBe('https://bsky.app/profile/ada.bsky.social/post/3lbxyz');

    Http::assertSent(function (Request $request) {
        $facet = $request['record']['facets'][0];
        $text = $request['record']['text'];

        return $request['repo'] === BSKY_DID
            && $request['collection'] === 'app.bsky.feed.post'
            && $request['record']['$type'] === 'app.bsky.feed.post'
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $request['record']['createdAt']) === 1
            // Facet indexes are byte offsets into the UTF-8 text.
            && substr($text, $facet['index']['byteStart'], $facet['index']['byteEnd'] - $facet['index']['byteStart']) === 'https://zenister.ai/blog'
            && $facet['features'][0]['uri'] === 'https://zenister.ai/blog';
    });
});

it('does not pretend to publish video', function () {
    $request = new PublishRequest('pt_1', 'With a video', [new PublishMedia('med_1', 'https://cdn.example.org/a.mp4', 'video/mp4')]);

    expect(fn () => app(BlueskyConnector::class)->plan($request))->toThrow(NotImplementedYet::class);
});

it('knows its text limit in graphemes', function () {
    $post = app(BlueskyConnector::class)->manifest()->postType('feed');

    expect($post->violations(new PublishRequest('pt_1', str_repeat('👩‍👩‍👧', 300))))->toBe([])
        ->and($post->violations(new PublishRequest('pt_1', str_repeat('a', 301)))[0]['code'])->toBe('text_too_long')
        ->and($post->violations(new PublishRequest('pt_1', ''))[0]['code'])->toBe('text_required');
});
