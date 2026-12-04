<?php

use App\Actions\Channels\CheckChannelHealth;
use App\Actions\Channels\DisconnectChannel;
use App\Connectors\Mastodon\MastodonConnector;
use App\Connectors\OAuth\OAuth2Connector;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\TokenSet;
use App\Enums\ChannelStatus;
use App\Models\Channel;
use App\Models\ConnectorApp;
use App\Support\SafeHttp;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Channels\ConnectsChannels;

uses(ConnectsChannels::class);

beforeEach(function () {
    [$this->user, $this->team] = $this->workspace();
    $this->enableConnector('mastodon', ['app_name' => 'Zenister Test']);
    $this->fakeDns();
    $this->actingAs($this->user);
});

afterEach(fn () => SafeHttp::resolveUsing(null));

function fakeMastodon(array $extra = []): void
{
    Http::fake([
        'https://mastodon.example.org/api/v1/apps' => Http::response(['id' => '9', 'client_id' => 'masto-client-id', 'client_secret' => 'masto-client-secret-0123']),
        'https://mastodon.example.org/oauth/token' => Http::response(['access_token' => 'masto-access-token', 'token_type' => 'Bearer', 'scope' => 'read:accounts write:statuses write:media read:notifications read:statuses write:favourites', 'created_at' => 1732500000]),
        'https://mastodon.example.org/api/v1/accounts/verify_credentials' => Http::response(['id' => '109', 'username' => 'ada', 'acct' => 'ada', 'display_name' => 'Ada', 'avatar' => 'https://files.mastodon.example.org/ada.png', 'url' => 'https://mastodon.example.org/@ada']),
        'https://mastodon.example.org/api/v2/instance' => Http::response(['configuration' => ['statuses' => ['max_characters' => 1000]]]),
        ...$extra,
    ]);
}

function mastodonChannel($test): Channel
{
    $app = ConnectorApp::query()->create([
        'platform' => 'mastodon',
        'label' => 'mastodon.example.org',
        'instance_host' => 'mastodon.example.org',
        'credentials' => ['client_id' => 'masto-client-id', 'client_secret' => 'masto-client-secret-0123'],
    ]);

    return $test->channelWithTokens($test->team, 'mastodon', new TokenSet('masto-access-token'), [
        'connector_app_id' => $app->id,
        'external_id' => '109@mastodon.example.org',
        'handle' => '@ada@mastodon.example.org',
        'metadata' => ['instance' => 'mastodon.example.org', 'max_characters' => 1000],
    ]);
}

it('registers an app on the server and sends the person there to sign in', function () {
    fakeMastodon();

    $location = $this->post('/app/channels/connect/mastodon', ['instance' => '@Ada@Mastodon.Example.org'])
        ->assertRedirect()->headers->get('Location');

    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith('https://mastodon.example.org/oauth/authorize?')
        ->and($query['client_id'])->toBe('masto-client-id')
        ->and($query['redirect_uri'])->toBe(url('/connect/mastodon/callback'))
        ->and($query['scope'])->toContain('write:statuses')
        ->and($query['code_challenge_method'])->toBe('S256')
        ->and($query['code_challenge'])->toBe(OAuth2Connector::pkceChallenge(session('connect.mastodon.pending.code_verifier')));

    $app = ConnectorApp::query()->where('instance_host', 'mastodon.example.org')->sole();

    // Stored per server, as the data model intends, and encrypted.
    expect($app->platform)->toBe('mastodon')
        ->and($app->is_active)->toBeFalse()
        ->and($app->credentials['client_secret'])->toBe('masto-client-secret-0123')
        ->and(DB::table('connector_apps')->where('id', $app->id)->value('credentials'))->not->toContain('masto-client-secret')
        ->and(session('connect.mastodon.app_id'))->toBe($app->id);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://mastodon.example.org/api/v1/apps'
        && $request['client_name'] === 'Zenister Test'
        && $request['redirect_uris'] === url('/connect/mastodon/callback')
        && str_contains($request['scopes'], 'write:statuses'));
});

it('registers on a server only once', function () {
    fakeMastodon();

    $this->post('/app/channels/connect/mastodon', ['instance' => 'mastodon.example.org']);
    $this->post('/app/channels/connect/mastodon', ['instance' => 'https://mastodon.example.org/']);

    expect(ConnectorApp::query()->whereNotNull('instance_host')->count())->toBe(1);

    Http::assertSentCount(1);
});

it('connects the account on the callback', function () {
    fakeMastodon();

    $location = $this->post('/app/channels/connect/mastodon', ['instance' => 'mastodon.example.org'])->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    $verifier = session('connect.mastodon.pending.code_verifier');

    $this->get("/connect/mastodon/callback?code=masto-code&state={$query['state']}")
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice.type', 'success');

    $channel = Channel::query()->sole();

    expect($channel->external_id)->toBe('109@mastodon.example.org')
        ->and($channel->handle)->toBe('@ada@mastodon.example.org')
        ->and($channel->name)->toBe('Ada')
        ->and($channel->metadata)->toMatchArray(['instance' => 'mastodon.example.org', 'account_id' => '109', 'max_characters' => 1000])
        ->and($channel->connector_app_id)->toBe(ConnectorApp::query()->where('instance_host', 'mastodon.example.org')->value('id'))
        ->and($channel->credential->access_token)->toBe('masto-access-token')
        ->and($channel->credential->refreshable)->toBeFalse()
        ->and($channel->credential->expires_at)->toBeNull()
        ->and($this->rawCredential($channel, 'access_token'))->not->toContain('masto-access-token');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://mastodon.example.org/oauth/token'
        && $request['code'] === 'masto-code'
        && $request['code_verifier'] === $verifier
        && $request['client_secret'] === 'masto-client-secret-0123');
});

it('refuses a server on a private network before making any request', function (string $instance, array $dns) {
    Http::fake();
    $this->fakeDns($dns);

    $this->post('/app/channels/connect/mastodon', ['instance' => $instance])
        ->assertSessionHasErrors('instance');

    Http::assertNothingSent();
    expect(ConnectorApp::query()->whereNotNull('instance_host')->count())->toBe(0);
})->with([
    'resolves to a private address' => ['internal.example.org', ['internal.example.org' => ['192.168.1.20']]],
    'resolves to loopback' => ['loop.example.org', ['loop.example.org' => ['127.0.0.1']]],
    'cloud metadata' => ['meta.example.org', ['meta.example.org' => ['169.254.169.254']]],
    'ip literal' => ['10.0.0.1', []],
    'localhost' => ['localhost', []],
    'with a port' => ['mastodon.example.org:8080', []],
]);

it('says so when the address is not a Mastodon server', function () {
    Http::fake(['*' => Http::response('<html>Not found</html>', 404)]);

    $this->post('/app/channels/connect/mastodon', ['instance' => 'blog.example.org'])
        ->assertSessionHasErrors('instance');

    expect(ConnectorApp::query()->whereNotNull('instance_host')->count())->toBe(0);
});

it('checks health with verify_credentials and needs a reconnect on 401', function () {
    $channel = mastodonChannel($this);

    fakeMastodon();
    expect(app(CheckChannelHealth::class)->handle($channel))->toBeNull()
        ->and($channel->fresh()->name)->toBe('Ada');

    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['error' => 'The access token was revoked'], 401)]);

    expect(app(CheckChannelHealth::class)->handle($channel)?->reason)->toBe('token_revoked')
        ->and($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired);
});

it('revokes the token on disconnect', function () {
    $channel = mastodonChannel($this);

    Http::fake(['https://mastodon.example.org/oauth/revoke' => Http::response([])]);

    app(DisconnectChannel::class)->handle($channel);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://mastodon.example.org/oauth/revoke'
        && $request['token'] === 'masto-access-token'
        && $request['client_id'] === 'masto-client-id');

    expect(DB::table('channel_credentials')->count())->toBe(0);
});

it('publishes a text post with an idempotency key that is stable for the target', function () {
    $channel = mastodonChannel($this);
    $connector = app(MastodonConnector::class);
    $context = app(ChannelContexts::class)->for($channel);
    $request = new PublishRequest('pt_42', 'Hello fediverse', options: ['visibility' => 'unlisted']);

    Http::fake(['https://mastodon.example.org/api/v1/statuses' => Http::response(['id' => '113', 'url' => 'https://mastodon.example.org/@ada/113'])]);

    $step = $connector->plan($request)->steps[0];
    $result = $connector->run($step, $request, $context, new Checkpoint);
    $connector->run($step, $request, $context, new Checkpoint);

    expect($step->repeatable)->toBeTrue()
        ->and($result->externalId)->toBe('113')
        ->and($result->url)->toBe('https://mastodon.example.org/@ada/113')
        ->and($connector->channelLimits($context))->toBe(['text_max' => 1000]);

    $keys = [];

    Http::assertSent(function (Request $request) use (&$keys) {
        $keys[] = $request->header('Idempotency-Key')[0] ?? null;

        return $request['status'] === 'Hello fediverse'
            && $request['visibility'] === 'unlisted'
            && $request->hasHeader('Authorization', 'Bearer masto-access-token');
    });

    expect(array_unique($keys))->toHaveCount(1)->and($keys[0])->not->toBeNull();
});

it('uses a different idempotency key when only the images of the status change', function () {
    $channel = mastodonChannel($this);
    $connector = app(MastodonConnector::class);
    $context = app(ChannelContexts::class)->for($channel);
    $request = new PublishRequest('pt_43', 'Same text', [new PublishMedia('m1', 'https://media.test/m1', 'image/png', 10)]);

    Http::fake(['https://mastodon.example.org/api/v1/statuses' => Http::response(['id' => '114', 'url' => 'https://mastodon.example.org/@ada/114'])]);

    $status = collect($connector->plan($request)->steps)->last();
    $send = fn (string $mediaId) => $connector->run($status, $request, $context, new Checkpoint(['media:0:ready' => ['id' => $mediaId]]));

    $send('501');
    $send('501');
    $send('502');

    $keys = Http::recorded()->map(fn ($pair) => $pair[0]->header('Idempotency-Key')[0])->values()->all();

    expect($keys)->toHaveCount(3)
        ->and($keys[0])->toBe($keys[1])
        ->and($keys[2])->not->toBe($keys[0]);
});
