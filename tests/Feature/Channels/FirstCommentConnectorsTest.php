<?php

use App\Connectors\Bluesky\BlueskyConnector;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Facebook\FacebookConnector;
use App\Connectors\Instagram\InstagramConnector;
use App\Connectors\LinkedIn\LinkedInConnector;
use App\Connectors\Mastodon\MastodonConnector;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\TokenSet;
use App\Connectors\Threads\ThreadsConnector;
use App\Connectors\WordPress\WordPressConnector;
use App\Connectors\X\XConnector;
use App\Connectors\YouTube\YouTubeConnector;
use App\Flows\Contracts\CommentsOnPosts;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Feature\Channels\RunsPublishers;
use Tests\Feature\Posts\Support\BuildsPosts;
use Tests\Feature\Posts\Support\RealChannels;

uses(BuildsPosts::class, RunsPublishers::class, RealChannels::class);

/*
| `commentOnPost()` of every connector that can put a first comment under
| its own post, against `Http::fake`. No request ever leaves the test.
*/
const FC_FB = 'https://graph.facebook.com/v27.0';
const FC_IG = 'https://graph.instagram.com/v27.0';
const FC_TH = 'https://graph.threads.net/v1.0';
const FC_YT = 'https://www.googleapis.com/youtube/v3';
const FC_LI = 'https://api.linkedin.com/rest';
const FC_X = 'https://api.x.com/2';
const FC_MASTO = 'https://mastodon.example.org/api/v1';
const FC_WP = 'https://blog.example.org/wp-json/wp/v2';
const FC_DID = 'did:plc:ewvi7nxzyoun6zhxrhs64oiz';
const FC_PDS = 'https://morel.us-east.host.bsky.network';
const FC_BSKY_POST = 'at://'.FC_DID.'/app.bsky.feed.post/3kabc';

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    Http::preventStrayRequests();

    $this->sent = fn (string $path, ?string $method = null) => $this->requestsTo($path, $method);

    $this->facebook = function (array $attributes = []) {
        $this->enableConnector('facebook', ['app_id' => 'fb-id', 'app_secret' => 'fb-secret-0123456789']);

        return $this->contextFor($this->channelWithTokens($this->team, 'facebook', new TokenSet('page-token-111'), ['external_id' => '111', 'kind' => 'page', 'name' => 'Corner Bakery', ...$attributes]));
    };

    $this->instagram = function (array $attributes = []) {
        $this->enableConnector('instagram', ['app_id' => 'ig-id', 'app_secret' => 'ig-secret-0123456789']);

        return $this->contextFor($this->channelWithTokens($this->team, 'instagram', new TokenSet('ig-token', expiresAt: CarbonImmutable::now()->addDays(50), refreshable: true), [
            'external_id' => '17841400000000001', 'kind' => 'business', 'name' => 'Corner Bakery', 'handle' => '@cornerbakery', ...$attributes,
        ]));
    };

    $this->threads = function () {
        $this->enableConnector('threads', ['app_id' => 'th-id', 'app_secret' => 'th-secret-0123456789']);

        return $this->contextFor($this->channelWithTokens($this->team, 'threads', new TokenSet('th-token', expiresAt: CarbonImmutable::now()->addDays(50), refreshable: true), [
            'external_id' => '2600000000000001', 'name' => 'Ada', 'handle' => '@ada',
        ]));
    };

    $this->youtube = function (array $attributes = []) {
        $this->enableConnector('youtube', ['client_id' => 'yt-id', 'client_secret' => 'yt-secret-0123']);

        return $this->contextFor($this->channelWithTokens($this->team, 'youtube', new TokenSet('yt-token', 'yt-refresh', CarbonImmutable::now()->addHour(), refreshable: true), [
            'external_id' => 'UCchannel', 'kind' => 'channel', 'name' => 'Corner Bakery TV',
            'scopes' => ['https://www.googleapis.com/auth/youtube.upload', 'https://www.googleapis.com/auth/youtube.force-ssl'],
            ...$attributes,
        ]));
    };

    $this->linkedin = function () {
        $this->enableConnector('linkedin', ['client_id' => 'li-client-id', 'client_secret' => 'li-client-secret-0123']);

        return $this->contextFor($this->channelWithTokens($this->team, 'linkedin', new TokenSet('li-access', expiresAt: CarbonImmutable::now()->addDays(60)), [
            'external_id' => 'urn:li:person:abc123', 'name' => 'Ada Lovelace', 'metadata' => ['account_type' => 'member'],
        ]));
    };

    $this->x = function () {
        $this->enableConnector('x', ['client_id' => 'x-client-id', 'client_secret' => 'x-client-secret-0123']);

        return $this->contextFor($this->channelWithTokens($this->team, 'x', new TokenSet('x-access', 'x-refresh', CarbonImmutable::now()->addHours(2), refreshable: true), [
            'external_id' => '2244994945', 'name' => 'Ada Lovelace', 'handle' => '@ada',
        ]));
    };
});

it('marks exactly the platforms that can take a first comment', function () {
    $registry = app(ConnectorRegistry::class);
    $can = [];

    foreach (['facebook', 'instagram', 'threads', 'youtube', 'linkedin', 'x', 'bluesky', 'mastodon', 'wordpress', 'telegram', 'tiktok', 'pinterest', 'tumblr', 'google_business'] as $platform) {
        $connector = $registry->get($platform);

        // The manifest and the contract must say the same thing.
        expect($connector instanceof CommentsOnPosts)->toBe(($connector->manifest()->features['firstComment'] ?? false) === true, $platform);

        if ($connector instanceof CommentsOnPosts) {
            $can[] = $platform;
        }
    }

    expect($can)->toBe(['facebook', 'instagram', 'threads', 'youtube', 'linkedin', 'x', 'bluesky', 'mastodon', 'wordpress']);
});

/*
| Facebook Pages
*/
it('comments on a Facebook post as the Page', function () {
    $ctx = ($this->facebook)(['scopes' => ['pages_manage_posts', 'pages_manage_engagement']]);
    Http::fake([FC_FB.'/111_222/comments' => Http::response(['id' => '222_999'])]);

    expect(app(FacebookConnector::class)->commentOnPost('111_222', 'Recipe in the link above', $ctx))->toBe('222_999');

    $request = ($this->sent)('/111_222/comments', 'POST')->sole();

    expect($request['message'])->toBe('Recipe in the link above')
        ->and($request->header('Authorization'))->toBe(['Bearer page-token-111'])
        ->and($request['appsecret_proof'])->toBe(hash_hmac('sha256', 'page-token-111', 'fb-secret-0123456789'));
});

it('does not ask Facebook when the Page connection may not comment', function () {
    $ctx = ($this->facebook)(['scopes' => ['pages_show_list', 'pages_manage_posts']]);
    Http::fake();

    expect(fn () => app(FacebookConnector::class)->commentOnPost('111_222', 'Hi', $ctx))
        ->toThrow(fn (PermanentError $e) => expect($e->reason)->toBe('permission_missing'));

    Http::assertNothingSent();
});

it('reports a Facebook refusal in Meta\'s terms', function () {
    $ctx = ($this->facebook)();

    Http::fake([FC_FB.'/111_222/comments' => Http::sequence()
        ->push(['error' => ['message' => 'Invalid OAuth access token.', 'code' => 190]], 400)
        ->push(['error' => ['message' => 'Application request limit reached', 'code' => 4]], 400)
        ->push([], 200)]);

    $connector = app(FacebookConnector::class);

    expect(fn () => $connector->commentOnPost('111_222', 'Hi', $ctx))->toThrow(AuthExpired::class)
        ->and(fn () => $connector->commentOnPost('111_222', 'Hi', $ctx))->toThrow(RateLimited::class)
        // Answered without an ID: nobody can say whether it happened.
        ->and(fn () => $connector->commentOnPost('111_222', 'Hi', $ctx))->toThrow(TransientError::class);
});

/*
| Instagram
*/
it('comments on an Instagram post', function () {
    $ctx = ($this->instagram)(['scopes' => ['instagram_business_basic', 'instagram_business_content_publish', 'instagram_business_manage_comments']]);
    Http::fake([FC_IG.'/17900000000000001/comments' => Http::response(['id' => '17950000000000009'])]);

    expect(app(InstagramConnector::class)->commentOnPost('17900000000000001', '#bakery #sourdough', $ctx))->toBe('17950000000000009');

    $request = ($this->sent)('/17900000000000001/comments', 'POST')->sole();

    expect($request['message'])->toBe('#bakery #sourdough')
        ->and($request->header('Authorization'))->toBe(['Bearer ig-token']);
});

it('refuses an Instagram comment that cannot be posted before asking', function () {
    $connector = app(InstagramConnector::class);
    Http::fake();

    expect(fn () => $connector->commentOnPost('1790', 'Hi', ($this->instagram)(['scopes' => ['instagram_business_basic', 'instagram_business_content_publish']])))
        ->toThrow(fn (PermanentError $e) => expect($e->reason)->toBe('permission_missing'));

    $ctx = ($this->instagram)(['external_id' => '17841400000000002']);

    expect(fn () => $connector->commentOnPost('1790', str_repeat('a', 2201), $ctx))
        ->toThrow(fn (InvalidInput $e) => expect($e->reason)->toBe('text_too_long'))
        ->and(fn () => $connector->commentOnPost('1790', implode(' ', array_map(fn (int $n) => "#tag{$n}", range(1, 31))), $ctx))
        ->toThrow(fn (InvalidInput $e) => expect($e->reason)->toBe('too_many_hashtags'));

    Http::assertNothingSent();
});

/*
| Threads
*/
it('replies under a Threads post: a text container, then publish', function () {
    $ctx = ($this->threads)();

    Http::fake([
        FC_TH.'/2600000000000001/threads' => Http::response(['id' => 'container-1']),
        FC_TH.'/2600000000000001/threads_publish' => Http::response(['id' => '18000000000000002']),
        FC_TH.'/container-1*' => Http::response(['status' => 'FINISHED']),
    ]);

    expect(app(ThreadsConnector::class)->commentOnPost('18000000000000001', 'Link: acme.io', $ctx))->toBe('18000000000000002');

    $container = ($this->sent)('/2600000000000001/threads', 'POST')->first(fn (Request $request) => ! str_contains($request->url(), 'threads_publish'));
    $publish = ($this->sent)('/threads_publish', 'POST')->sole();

    expect($container['media_type'])->toBe('TEXT')
        ->and($container['text'])->toBe('Link: acme.io')
        ->and($container['reply_to_id'])->toBe('18000000000000001')
        ->and($publish['creation_id'])->toBe('container-1');
});

it('waits for a Threads reply container and publishes again while Threads cannot find it', function () {
    Sleep::fake();
    $ctx = ($this->threads)();
    $notFound = ['error' => ['message' => 'The requested resource does not exist', 'code' => 24, 'error_subcode' => 4279009]];

    Http::fake([
        FC_TH.'/2600000000000001/threads_publish' => Http::sequence()->push($notFound, 400)->push(['id' => '18000000000000002']),
        FC_TH.'/2600000000000001/threads' => Http::response(['id' => 'container-1']),
        FC_TH.'/container-1*' => Http::sequence()
            ->push(['status' => 'IN_PROGRESS'])
            ->push(['status' => 'FINISHED'])
            ->push(['status' => 'FINISHED']),
    ]);

    expect(app(ThreadsConnector::class)->commentOnPost('18000000000000001', 'Thanks!', $ctx))->toBe('18000000000000002')
        ->and(($this->sent)('/threads_publish', 'POST'))->toHaveCount(2);

    Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(3)->seconds()]);
});

it('does not publish a Threads reply again once its container says it went out', function () {
    Sleep::fake();
    $ctx = ($this->threads)();

    Http::fake([
        FC_TH.'/2600000000000001/threads_publish' => Http::response(['error' => ['message' => 'Please retry', 'code' => 2, 'is_transient' => true]], 400),
        FC_TH.'/2600000000000001/threads' => Http::response(['id' => 'container-1']),
        FC_TH.'/container-1*' => Http::sequence()->push(['status' => 'FINISHED'])->push(['status' => 'PUBLISHED']),
    ]);

    expect(fn () => app(ThreadsConnector::class)->commentOnPost('1800', 'Hi', $ctx))->toThrow(TransientError::class)
        ->and(($this->sent)('/threads_publish', 'POST'))->toHaveCount(1);
});

it('does not publish a Threads reply whose container was refused, or one that is too long', function () {
    $ctx = ($this->threads)();
    Http::fake([FC_TH.'/2600000000000001/threads' => Http::response(['error' => ['message' => 'Unsupported post request', 'code' => 100]], 400)]);

    $connector = app(ThreadsConnector::class);

    expect(fn () => $connector->commentOnPost('1800', 'Hi', $ctx))->toThrow(PermanentError::class)
        ->and(fn () => $connector->commentOnPost('1800', str_repeat('a', 501), $ctx))->toThrow(InvalidInput::class)
        ->and(($this->sent)('/threads_publish'))->toHaveCount(0)
        ->and(($this->sent)('/threads'))->toHaveCount(1);
});

/*
| YouTube
*/
it('comments on a YouTube video as the channel', function () {
    $ctx = ($this->youtube)();
    Http::fake([FC_YT.'/commentThreads*' => Http::response(['id' => 'Ugx-comment-1'])]);

    expect(app(YouTubeConnector::class)->commentOnPost('dQw4w9WgXcQ', 'Chapters below', $ctx))->toBe('Ugx-comment-1');

    $request = ($this->sent)('/commentThreads', 'POST')->sole();

    expect($request->url())->toBe(FC_YT.'/commentThreads?part=snippet')
        ->and($request->data())->toBe(['snippet' => ['channelId' => 'UCchannel', 'videoId' => 'dQw4w9WgXcQ', 'topLevelComment' => ['snippet' => ['textOriginal' => 'Chapters below']]]])
        ->and($request->header('Authorization'))->toBe(['Bearer yt-token']);
});

it('says why a YouTube comment could not be placed', function () {
    $connector = app(YouTubeConnector::class);
    $error = fn (string $reason) => ['error' => ['code' => 403, 'message' => 'no', 'errors' => [['reason' => $reason]]]];

    Http::fake([FC_YT.'/commentThreads*' => Http::sequence()->push($error('commentsDisabled'), 403)->push($error('rateLimitExceeded'), 403)]);

    // A connection that may only upload is not asked at all.
    expect(fn () => $connector->commentOnPost('vid', 'Hi', ($this->youtube)(['scopes' => ['https://www.googleapis.com/auth/youtube.upload']])))
        ->toThrow(fn (PermanentError $e) => expect($e->reason)->toBe('permission_missing'));

    Http::assertNothingSent();

    $ctx = ($this->youtube)(['external_id' => 'UCother']);

    expect(fn () => $connector->commentOnPost('vid', 'Hi', $ctx))
        ->toThrow(fn (PermanentError $e) => expect($e->reason)->toBe('feature_not_available')->and($e->getMessage())->toContain('switched off'))
        ->and(fn () => $connector->commentOnPost('vid', 'Hi', $ctx))
        ->toThrow(fn (RateLimited $e) => expect($e->isRetryable())->toBeTrue());
});

/*
| LinkedIn
*/
it('comments on a LinkedIn post as its author', function () {
    $ctx = ($this->linkedin)();
    $urn = 'urn:li:share:7100000000000000001';

    Http::fake([FC_LI.'/socialActions/*' => Http::response(['id' => '7100000000000000099'], 201, ['x-restli-id' => 'urn:li:comment:(urn:li:activity:71,7100000000000000099)'])]);

    expect(app(LinkedInConnector::class)->commentOnPost($urn, 'Full report: acme.io/report', $ctx))->toBe('urn:li:comment:(urn:li:activity:71,7100000000000000099)');

    $request = ($this->sent)('/socialActions/', 'POST')->sole();

    expect($request->url())->toBe(FC_LI.'/socialActions/'.rawurlencode($urn).'/comments')
        ->and($request->data())->toBe(['actor' => 'urn:li:person:abc123', 'object' => $urn, 'message' => ['text' => 'Full report: acme.io/report']])
        ->and($request->header('LinkedIn-Version'))->not->toBe([])
        ->and($request->header('Authorization'))->toBe(['Bearer li-access']);
});

it('reports a LinkedIn refusal and a comment that is too long', function () {
    $ctx = ($this->linkedin)();
    Http::fake([FC_LI.'/socialActions/*' => Http::sequence()->push(['message' => 'Token expired', 'code' => 'EXPIRED_ACCESS_TOKEN'], 401)->push(['message' => 'Not enough permissions'], 403)]);

    $connector = app(LinkedInConnector::class);

    expect(fn () => $connector->commentOnPost('urn:li:share:1', 'Hi', $ctx))->toThrow(AuthExpired::class)
        ->and(fn () => $connector->commentOnPost('urn:li:share:1', 'Hi', $ctx))->toThrow(PermanentError::class)
        ->and(fn () => $connector->commentOnPost('urn:li:share:1', str_repeat('a', 1251), $ctx))->toThrow(InvalidInput::class)
        ->and(($this->sent)('/socialActions/'))->toHaveCount(2);
});

/*
| X
*/
it('replies under a post on X', function () {
    $ctx = ($this->x)();
    Http::fake([FC_X.'/tweets' => Http::response(['data' => ['id' => '1900000000000000002', 'text' => 'More: acme.io']], 201)]);

    expect(app(XConnector::class)->commentOnPost('1900000000000000001', 'More: acme.io', $ctx))->toBe('1900000000000000002');

    $request = ($this->sent)('/tweets', 'POST')->sole();

    expect($request->data())->toBe(['text' => 'More: acme.io', 'reply' => ['in_reply_to_tweet_id' => '1900000000000000001']])
        ->and($request->header('Authorization'))->toBe(['Bearer x-access']);
});

it('reports what X said, and never asks about something that is not a post', function () {
    $ctx = ($this->x)();

    Http::fake([FC_X.'/tweets' => Http::sequence()
        ->push(['detail' => 'You are not allowed to create a Tweet with duplicate content.', 'title' => 'Forbidden'], 403)
        ->push(['title' => 'Too Many Requests'], 429, ['x-rate-limit-reset' => (string) now()->addMinutes(5)->getTimestamp()])]);

    $connector = app(XConnector::class);

    expect(fn () => $connector->commentOnPost('19', 'Hi', $ctx))->toThrow(fn (PermanentError $e) => expect($e->reason)->toBe('duplicate_content'))
        ->and(fn () => $connector->commentOnPost('19', 'Hi', $ctx))->toThrow(fn (RateLimited $e) => expect($e->retryAfter)->toBe(300))
        ->and(fn () => $connector->commentOnPost('at://not-a-tweet', 'Hi', $ctx))->toThrow(fn (PermanentError $e) => expect($e->reason)->toBe('destination_not_found'))
        ->and(($this->sent)('/tweets'))->toHaveCount(2);
});

/*
| Bluesky
*/
it('replies under a Bluesky post, naming it by URI and CID', function () {
    $ctx = $this->contextFor($this->blueskyChannel($this->team));

    Http::fake([
        FC_PDS.'/xrpc/com.atproto.repo.getRecord*' => Http::response(['uri' => FC_BSKY_POST, 'cid' => 'bafy-post', 'value' => ['text' => 'Hello']]),
        FC_PDS.'/xrpc/com.atproto.repo.createRecord' => Http::response(['uri' => 'at://'.FC_DID.'/app.bsky.feed.post/3kreply', 'cid' => 'bafy-reply']),
    ]);

    expect(app(BlueskyConnector::class)->commentOnPost(FC_BSKY_POST, 'More at https://acme.io', $ctx))->toBe('at://'.FC_DID.'/app.bsky.feed.post/3kreply');

    $lookup = ($this->sent)('getRecord', 'GET')->sole();
    $record = ($this->sent)('createRecord', 'POST')->sole();
    $parent = ['uri' => FC_BSKY_POST, 'cid' => 'bafy-post'];

    expect($lookup->url())->toContain('rkey=3kabc')->toContain('collection=app.bsky.feed.post')
        ->and($record['repo'])->toBe(FC_DID)
        ->and($record['collection'])->toBe('app.bsky.feed.post')
        ->and($record['record']['text'])->toBe('More at https://acme.io')
        ->and($record['record']['reply'])->toBe(['root' => $parent, 'parent' => $parent])
        ->and($record['record']['facets'][0]['features'][0]['uri'])->toBe('https://acme.io');
});

it('does not reply on Bluesky when the post is gone or the session has expired', function () {
    $ctx = $this->contextFor($this->blueskyChannel($this->team));

    Http::fake([FC_PDS.'/xrpc/com.atproto.repo.getRecord*' => Http::sequence()
        ->push(['error' => 'RecordNotFound', 'message' => 'Could not locate record'], 400)
        ->push(['error' => 'ExpiredToken', 'message' => 'Token has expired'], 400)]);

    $connector = app(BlueskyConnector::class);

    expect(fn () => $connector->commentOnPost(FC_BSKY_POST, 'Hi', $ctx))->toThrow(fn (PermanentError $e) => expect($e->reason)->toBe('destination_not_found'))
        ->and(fn () => $connector->commentOnPost(FC_BSKY_POST, 'Hi', $ctx))->toThrow(AuthExpired::class)
        ->and(fn () => $connector->commentOnPost(FC_BSKY_POST, str_repeat('a', 301), $ctx))->toThrow(InvalidInput::class)
        ->and(($this->sent)('createRecord'))->toHaveCount(0);
});

/*
| Mastodon
*/
it('replies under a Mastodon post with a key that makes a repeat harmless', function () {
    $ctx = $this->contextFor($this->mastodonChannel($this->team));
    Http::fake([FC_MASTO.'/statuses' => Http::response(['id' => '110000000000000002', 'url' => 'https://mastodon.example.org/@ada/110000000000000002'])]);

    $connector = app(MastodonConnector::class);

    expect($connector->commentOnPost('110000000000000001', 'Sources in the thread', $ctx))->toBe('110000000000000002')
        ->and($connector->commentOnPost('110000000000000001', 'Sources in the thread', $ctx))->toBe('110000000000000002');

    [$first, $second] = ($this->sent)('/statuses', 'POST')->all();

    expect($first->data())->toBe(['status' => 'Sources in the thread', 'in_reply_to_id' => '110000000000000001'])
        ->and($first->header('Authorization'))->toBe(['Bearer masto-access-token'])
        ->and($first->header('Idempotency-Key')[0])->toHaveLength(64)
        ->and($second->header('Idempotency-Key'))->toBe($first->header('Idempotency-Key'));
});

it('keeps a Mastodon reply inside the server\'s limit and reports a dead token', function () {
    $ctx = $this->contextFor($this->mastodonChannel($this->team, 100));
    Http::fake([FC_MASTO.'/statuses' => Http::response(['error' => 'The access token is invalid'], 401)]);

    $connector = app(MastodonConnector::class);

    expect(fn () => $connector->commentOnPost('1', str_repeat('a', 101), $ctx))->toThrow(InvalidInput::class)
        ->and(fn () => $connector->commentOnPost('1', 'Hi', $ctx))->toThrow(AuthExpired::class)
        ->and(($this->sent)('/statuses'))->toHaveCount(1);
});

/*
| WordPress
*/
it('comments on a WordPress article as the connected user', function () {
    $ctx = $this->contextFor($this->wordpressChannel($this->team));
    Http::fake([FC_WP.'/comments' => Http::response(['id' => 77, 'post' => 42, 'status' => 'approved'], 201)]);

    expect(app(WordPressConnector::class)->commentOnPost('42', 'Corrections welcome below.', $ctx))->toBe('77');

    $request = ($this->sent)('/wp/v2/comments', 'POST')->sole();

    expect($request->data())->toBe(['post' => 42, 'content' => 'Corrections welcome below.'])
        ->and($request->header('Authorization'))->toBe(['Basic '.base64_encode('ada:abcd efgh ijkl mnop qrst uvwx')]);
});

it('says so when a WordPress article takes no comments', function () {
    $ctx = $this->contextFor($this->wordpressChannel($this->team));

    Http::fake([FC_WP.'/comments' => Http::sequence()
        ->push(['code' => 'rest_comment_closed', 'message' => 'Sorry, comments are closed for this item.'], 403)
        ->push(['code' => 'comment_duplicate', 'message' => 'Duplicate comment detected'], 409)
        ->push(['code' => 'incorrect_password', 'message' => 'The provided password is an invalid application password.'], 401)]);

    $connector = app(WordPressConnector::class);

    expect(fn () => $connector->commentOnPost('42', 'Hi', $ctx))->toThrow(fn (PermanentError $e) => expect($e->reason)->toBe('feature_not_available'))
        ->and(fn () => $connector->commentOnPost('42', 'Hi', $ctx))->toThrow(fn (PermanentError $e) => expect($e->reason)->toBe('duplicate_content'))
        ->and(fn () => $connector->commentOnPost('42', 'Hi', $ctx))->toThrow(AuthExpired::class)
        ->and(fn () => $connector->commentOnPost('not-a-number', 'Hi', $ctx))->toThrow(fn (PermanentError $e) => expect($e->reason)->toBe('destination_not_found'))
        ->and(($this->sent)('/wp/v2/comments'))->toHaveCount(3);
});
