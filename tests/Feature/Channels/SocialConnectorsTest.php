<?php

use App\Actions\Channels\CheckChannelHealth;
use App\Actions\Channels\DisconnectChannel;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Facebook\FacebookConnector;
use App\Connectors\LinkedIn\LinkedInConnector;
use App\Connectors\Pinterest\PinterestConnector;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectAttempt;
use App\Connectors\Runtime\ConnectedAccount;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\TokenSet;
use App\Connectors\Tumblr\TumblrConnector;
use App\Connectors\X\XConnector;
use App\Enums\ChannelStatus;
use App\Models\Channel;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Posts\Support\BuildsPosts;
use Tests\Feature\Posts\Support\SocialChannels;

uses(BuildsPosts::class, SocialChannels::class);

/*
| Connecting X, LinkedIn, Pinterest and Tumblr, at the level of the
| connector: what `finish()` returns is the contract with the framework
| (which picks between several accounts). Against `Http::fake`.
*/
beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    Http::preventStrayRequests();

    $this->sent = fn (string $path) => Http::recorded(fn (Request $request) => str_contains($request->url(), $path))->map(fn ($pair) => $pair[0])->values();

    $this->attempt = function (string $platform, array $credentials, array $pending = []): ConnectAttempt {
        $this->enableConnector($platform, $credentials);

        return new ConnectAttempt(
            platform: $platform,
            app: app(ChannelContexts::class)->app($platform),
            redirectUri: "https://zenister.test/connect/{$platform}/callback",
            state: 'state-1',
            scopes: app(ConnectorRegistry::class)->scopes($platform),
            pending: $pending,
        );
    };
});

const LI_CREDENTIALS = ['client_id' => 'li-client-id', 'client_secret' => 'li-client-secret-0123'];

function fakeLinkedInSignIn(string $scope, array $more = []): void
{
    Http::fake([
        'https://www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'li-access', 'expires_in' => 5184000, 'scope' => $scope]),
        'https://api.linkedin.com/v2/userinfo' => Http::response(['sub' => 'abc123', 'name' => 'Ada Lovelace', 'picture' => 'https://media.licdn.com/ada.jpg']),
        ...$more,
    ]);
}

it('offers a publisher for all four once they are switched on', function () {
    $this->xChannel($this->team);
    $this->linkedinChannel($this->team);
    $this->pinterestChannel($this->team);
    $this->tumblrChannel($this->team);

    foreach (['x' => XConnector::class, 'linkedin' => LinkedInConnector::class, 'pinterest' => PinterestConnector::class, 'tumblr' => TumblrConnector::class] as $platform => $class) {

        expect(app(ConnectorRegistry::class)->publisher($platform))->toBeInstanceOf(Publisher::class)->toBeInstanceOf($class);
    }
});

it('lists the options of each platform in its manifest', function () {
    $options = fn (string $class) => collect(app($class)->manifest()->toArray()['options'])->keyBy('name');

    expect($options(PinterestConnector::class)['board_id'])->toMatchArray(['type' => 'resource', 'required' => true, 'resource' => 'boards'])
        ->and($options(PinterestConnector::class)['board_section_id'])->toMatchArray(['resource' => 'board_sections', 'depends_on' => 'board_id'])
        ->and($options(XConnector::class)['reply_settings']['choices'][0])->toBe(['value' => 'following', 'label' => 'Accounts you follow'])
        ->and($options(LinkedInConnector::class)->keys()->all())->toBe(['visibility', 'link_url', 'link_title', 'link_description', 'media_title'])
        ->and($options(TumblrConnector::class)->keys()->all())->toBe(['title', 'tags', 'link_url', 'link_title', 'link_description', 'source_url']);
});

/*
| X: optional scopes
*/
it('connects an X account that did not grant media.write, for text only', function () {
    $this->enableConnector('x', ['client_id' => 'x-client-id', 'client_secret' => 'x-client-secret-0123']);
    $this->actingAs($this->user);

    Http::fake([
        'https://api.x.com/2/oauth2/token' => Http::response(['access_token' => 'x-access', 'refresh_token' => 'x-refresh', 'expires_in' => 7200, 'scope' => 'tweet.read tweet.write users.read offline.access']),
        'https://api.x.com/2/users/me*' => Http::response(['data' => ['id' => '2244994945', 'name' => 'Ada', 'username' => 'ada']]),
    ]);

    parse_str((string) parse_url($this->post('/app/channels/connect/x')->headers->get('Location'), PHP_URL_QUERY), $query);

    // Asked for all the same: the consent screen offers media uploads.
    expect($query['scope'])->toContain('media.write');

    $this->get("/connect/x/callback?code=code-1&state={$query['state']}");

    $channel = Channel::query()->sole();

    expect($channel->status)->toBe(ChannelStatus::Active)
        ->and($channel->scopes)->not->toContain('media.write')
        ->and(app(XConnector::class)->channelLimits($this->contextFor($channel))['media_max'])->toBe(0)
        ->and(app(ConnectorRegistry::class)->requiredScopes('x'))->toBe(['tweet.read', 'tweet.write', 'users.read', 'offline.access']);
});

/*
| LinkedIn
*/
it('returns the member and every Page they may post as from one LinkedIn sign-in', function () {
    fakeLinkedInSignIn('openid,profile,w_member_social,w_organization_social,rw_organization_admin', [
        'https://api.linkedin.com/rest/organizationAcls*' => Http::response(['elements' => [
            ['role' => 'ADMINISTRATOR', 'organization' => 'urn:li:organization:5515715', 'state' => 'APPROVED'],
            ['role' => 'CONTENT_ADMINISTRATOR', 'organizationTarget' => 'urn:li:organization:777', 'state' => 'APPROVED'],
            // An analyst cannot post.
            ['role' => 'ANALYST', 'organization' => 'urn:li:organization:999', 'state' => 'APPROVED'],
        ]]),
        'https://api.linkedin.com/rest/organizations/5515715' => Http::response(['id' => 5515715, 'localizedName' => 'Analytical Engines', 'vanityName' => 'analytical-engines']),
        'https://api.linkedin.com/rest/organizations/777' => Http::response(['message' => 'nope'], 403),
    ]);

    $accounts = app(LinkedInConnector::class)->finish(($this->attempt)('linkedin', LI_CREDENTIALS), ['code' => 'li-code', 'state' => 'state-1']);

    expect($accounts)->toHaveCount(3)->each->toBeInstanceOf(ConnectedAccount::class)
        ->and(array_map(fn (ConnectedAccount $account) => [$account->kind, $account->profile->externalId, $account->profile->name], $accounts))->toBe([
            ['profile', 'urn:li:person:abc123', 'Ada Lovelace'],
            ['page', 'urn:li:organization:5515715', 'Analytical Engines'],
            ['page', 'urn:li:organization:777', 'LinkedIn Page 777'],
        ])
        ->and($accounts[1]->profile->handle)->toBe('analytical-engines')
        ->and($accounts[1]->profile->profileUrl)->toBe('https://www.linkedin.com/company/analytical-engines/')
        ->and($accounts[1]->profile->metadata)->toBe(['account_type' => 'organization', 'member_urn' => 'urn:li:person:abc123'])
        // One token for all of them, good for 60 days and not refreshable.
        ->and($accounts[2]->tokens->accessToken)->toBe('li-access')
        ->and($accounts[0]->tokens->refreshable)->toBeFalse()
        ->and($accounts[0]->tokens->expiresAt->equalTo(CarbonImmutable::now()->addDays(60)))->toBeTrue();

    $acls = ($this->sent)('/rest/organizationAcls')->sole();

    expect($acls['q'])->toBe('roleAssignee')
        ->and($acls->header('LinkedIn-Version')[0])->toBe(LinkedInConnector::DEFAULT_VERSION)
        ->and($acls->header('X-Restli-Protocol-Version')[0])->toBe('2.0.0');
});

it('connects only the member when LinkedIn gives no access to Pages', function (string $scope, int $aclStatus) {
    fakeLinkedInSignIn($scope, ['https://api.linkedin.com/rest/organizationAcls*' => Http::response(['message' => 'Not enough permissions'], $aclStatus)]);

    $accounts = app(LinkedInConnector::class)->finish(($this->attempt)('linkedin', LI_CREDENTIALS), ['code' => 'li-code']);

    expect($accounts)->toHaveCount(1)->and($accounts[0]->kind)->toBe('profile');
})->with([
    'the Page permissions were not granted' => ['openid,profile,w_member_social', 500],
    'the app has no access to the Pages API' => ['openid,profile,w_member_social,w_organization_social', 403],
]);

it('says so when LinkedIn granted nothing to post with', function () {
    fakeLinkedInSignIn('openid,profile');

    expect(fn () => app(LinkedInConnector::class)->finish(($this->attempt)('linkedin', LI_CREDENTIALS), ['code' => 'li-code']))
        ->toThrow(fn (InvalidInput $e) => expect($e->reason)->toBe('permission_missing'));
});

it('leaves the permissions to the configuration when the Facebook app uses Login for Business', function () {
    $query = function (array $credentials): array {
        parse_str((string) parse_url(app(FacebookConnector::class)->start(($this->attempt)('facebook', $credentials))->url, PHP_URL_QUERY), $query);

        return $query;
    };
    $credentials = ['app_id' => 'fb-app-id', 'app_secret' => 'fb-app-secret-0123'];

    expect($query($credentials))->toHaveKey('scope')->not->toHaveKey('config_id')
        // A scope the app lacks (pages_messaging) makes Meta refuse the whole login.
        ->and($query([...$credentials, 'config_id' => '123456789']))->toHaveKey('config_id', '123456789')->not->toHaveKey('scope');
});

it('does not ask LinkedIn for Page permissions when the admin says the app has none', function () {
    $scopes = fn (array $credentials) => explode(' ', (string) collect(explode('&', (string) parse_url(app(LinkedInConnector::class)->start(($this->attempt)('linkedin', $credentials))->url, PHP_URL_QUERY)))
        ->mapWithKeys(fn (string $pair) => [explode('=', $pair)[0] => rawurldecode(explode('=', $pair)[1] ?? '')])['scope']);

    expect($scopes(LI_CREDENTIALS))->toContain('w_organization_social')
        ->and($scopes([...LI_CREDENTIALS, 'pages' => 'off']))->toBe(['openid', 'profile', 'w_member_social'])
        // A profile-only connect is complete: the Page scopes are optional.
        ->and(app(ConnectorRegistry::class)->requiredScopes('linkedin'))->toBe(['openid', 'profile', 'w_member_social']);
});

it('needs a reconnect once a LinkedIn token without refresh has run out, without calling LinkedIn', function () {
    $channel = $this->linkedinChannel($this->team, tokens: new TokenSet(accessToken: 'li-access', expiresAt: CarbonImmutable::now()->subMinute()));

    $problem = app(CheckChannelHealth::class)->handle($channel);

    expect($problem)->toBeInstanceOf(AuthExpired::class)
        ->and($problem->reason)->toBe('token_expired')
        ->and($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($channel->fresh()->status_reason)->toBe('token_expired');

    Http::assertNothingSent();
});

it('checks a LinkedIn Page by reading the Page, and never revokes the shared token', function () {
    $page = $this->linkedinChannel($this->team, ['external_id' => 'urn:li:organization:5515715', 'kind' => 'page', 'name' => 'Old name', 'metadata' => ['account_type' => 'organization', 'member_urn' => 'urn:li:person:abc123']]);

    Http::fake(['https://api.linkedin.com/rest/organizations/5515715' => Http::response(['localizedName' => 'Analytical Engines', 'vanityName' => 'analytical-engines'])]);

    expect(app(CheckChannelHealth::class)->handle($page))->toBeNull()
        ->and($page->fresh()->name)->toBe('Analytical Engines')
        ->and($page->fresh()->metadata['member_urn'])->toBe('urn:li:person:abc123');

    app(DisconnectChannel::class)->handle($page->fresh());

    // The member's own channel uses the same token: nothing is revoked.
    expect(Http::recorded())->toHaveCount(1)->and($page->fresh()->status)->toBe(ChannelStatus::Disconnected);
});

/*
| Pinterest
*/
it('connects a Pinterest account and asks for a refresh token that can be renewed', function () {
    Http::fake([
        'https://api.pinterest.com/v5/oauth/token' => Http::response(['access_token' => 'pin-access', 'refresh_token' => 'pin-refresh', 'expires_in' => 2592000, 'refresh_token_expires_in' => 5184000, 'scope' => 'boards:read boards:write pins:read pins:write user_accounts:read']),
        'https://api.pinterest.com/v5/user_account' => Http::response(['id' => '549755885175', 'username' => 'adapins', 'account_type' => 'BUSINESS', 'business_name' => 'Ada Pins', 'profile_image' => 'https://i.pinimg.com/ada.jpg']),
    ]);

    $accounts = app(PinterestConnector::class)->finish(($this->attempt)('pinterest', ['app_id' => 'pin-app-id', 'app_secret' => 'pin-app-secret-0123']), ['code' => 'pin-code']);
    $token = ($this->sent)('/oauth/token')->sole();

    expect($accounts)->toHaveCount(1)
        ->and($accounts[0]->profile->externalId)->toBe('549755885175')
        ->and($accounts[0]->profile->name)->toBe('Ada Pins')
        ->and($accounts[0]->profile->handle)->toBe('@adapins')
        ->and($accounts[0]->tokens->refreshable)->toBeTrue()
        ->and($accounts[0]->tokens->refreshExpiresAt->equalTo(CarbonImmutable::now()->addDays(60)))->toBeTrue()
        ->and($accounts[0]->scopes)->toContain('pins:write')
        ->and($token['continuous_refresh'])->toBe('true')
        ->and($token->header('Authorization')[0])->toBe('Basic '.base64_encode('pin-app-id:pin-app-secret-0123'))
        ->and(app(ConnectorRegistry::class)->requiredScopes('pinterest'))->toContain('boards:write');
});

it('lists the boards of a Pinterest account across pages, and the sections of a board', function () {
    $connector = app(PinterestConnector::class);
    $context = $this->contextFor($this->pinterestChannel($this->team));

    Http::fake([
        'https://api.pinterest.com/v5/boards/901/sections*' => Http::response(['items' => [['id' => 's1', 'name' => 'Spring']], 'bookmark' => null]),
        'https://api.pinterest.com/v5/boards?*' => Http::sequence()
            ->push(['items' => [['id' => '901', 'name' => 'Recipes', 'privacy' => 'PUBLIC', 'media' => ['image_cover_url' => 'https://i.pinimg.com/c.jpg']]], 'bookmark' => 'next-page'])
            ->push(['items' => [['id' => '902', 'name' => 'Secret plans', 'privacy' => 'SECRET']], 'bookmark' => null]),
    ]);

    $boards = $connector->resources('boards', $context);
    $pages = ($this->sent)('/v5/boards');

    expect(array_column($boards, 'name', 'id'))->toBe(['901' => 'Recipes', '902' => 'Secret plans'])
        ->and($boards[0])->toMatchArray(['privacy' => 'PUBLIC', 'image' => 'https://i.pinimg.com/c.jpg'])
        ->and((int) $pages[0]['page_size'])->toBe(250)
        ->and($pages[1]['bookmark'])->toBe('next-page')
        ->and($connector->resources('board_sections', $context, ['board_id' => '901']))->toBe([['id' => 's1', 'name' => 'Spring', 'board_id' => '901']])
        ->and(fn () => $connector->resources('board_sections', $context))->toThrow(InvalidInput::class)
        ->and($connector->resources('playlists', $context))->toBe([]);
});

/*
| Tumblr
*/
it('returns every blog of a Tumblr account the person can post to', function () {
    Http::fake([
        'https://api.tumblr.com/v2/oauth2/token' => Http::response(['access_token' => 'tu-access', 'refresh_token' => 'tu-refresh', 'expires_in' => 2520, 'scope' => 'basic write offline_access']),
        'https://api.tumblr.com/v2/user/info' => Http::response(['response' => ['user' => ['name' => 'ada', 'blogs' => [
            ['name' => 'adawrites', 'title' => 'Ada Writes', 'uuid' => 't:blog-uuid-1', 'url' => 'https://adawrites.tumblr.com/', 'primary' => true, 'admin' => true, 'avatar' => [['width' => 512, 'url' => 'https://64.media.tumblr.com/a.png']]],
            ['name' => 'engine-notes', 'title' => '', 'uuid' => 't:blog-uuid-2', 'url' => 'https://engine-notes.tumblr.com/', 'primary' => false, 'admin' => true],
            // A group blog the person cannot post to.
            ['name' => 'someone-elses', 'title' => 'Group', 'uuid' => 't:blog-uuid-3', 'admin' => false],
        ]]]]),
    ]);

    $accounts = app(TumblrConnector::class)->finish(($this->attempt)('tumblr', ['consumer_key' => 'tu-key', 'consumer_secret' => 'tu-secret-0123']), ['code' => 'tu-code']);

    expect(array_map(fn (ConnectedAccount $account) => [$account->kind, $account->profile->externalId, $account->profile->name, $account->profile->handle], $accounts))->toBe([
        ['blog', 't:blog-uuid-1', 'Ada Writes', 'adawrites'],
        ['blog', 't:blog-uuid-2', 'engine-notes', 'engine-notes'],
    ])
        ->and($accounts[0]->profile->avatarUrl)->toBe('https://64.media.tumblr.com/a.png')
        ->and($accounts[0]->profile->metadata)->toMatchArray(['blog_name' => 'adawrites', 'primary' => true])
        ->and($accounts[1]->tokens->refreshToken)->toBe('tu-refresh')
        ->and($accounts[1]->tokens->refreshable)->toBeTrue()
        ->and($accounts[1]->scopes)->toBe(['basic', 'write', 'offline_access']);
});

it('says so when a Tumblr account has no blog to post to', function () {
    Http::fake([
        'https://api.tumblr.com/v2/oauth2/token' => Http::response(['access_token' => 'tu-access', 'expires_in' => 2520]),
        'https://api.tumblr.com/v2/user/info' => Http::response(['response' => ['user' => ['name' => 'ada', 'blogs' => []]]]),
    ]);

    expect(fn () => app(TumblrConnector::class)->finish(($this->attempt)('tumblr', ['consumer_key' => 'tu-key', 'consumer_secret' => 'tu-secret-0123']), ['code' => 'tu-code']))
        ->toThrow(fn (InvalidInput $e) => expect($e->reason)->toBe('no_account'));
});

it('needs a reconnect when the Tumblr account no longer has the blog', function () {
    $channel = $this->tumblrChannel($this->team);

    Http::fake(['https://api.tumblr.com/v2/user/info' => Http::response(['response' => ['user' => ['name' => 'ada', 'blogs' => [['name' => 'other', 'uuid' => 't:other']]]]])]);

    expect(app(CheckChannelHealth::class)->handle($channel))->toBeInstanceOf(AuthExpired::class)
        ->and($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($channel->fresh()->status_reason)->toBe('account_mismatch');
});
