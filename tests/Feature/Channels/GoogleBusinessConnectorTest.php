<?php

use App\Connectors\Exceptions\AppCredentialsError;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\QuotaExceeded;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\GoogleBusiness\GoogleBusinessConnector;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Enums\PostTargetStatus;
use App\Exceptions\Posts\PostValidationFailed;
use App\Models\PublishStep;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Channels\RunsPublishers;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class, RunsPublishers::class);

const GBP_ACCOUNTS = 'https://mybusinessaccountmanagement.googleapis.com/v1/accounts';
const GBP_INFO = 'https://mybusinessbusinessinformation.googleapis.com/v1';
const GBP_POSTS = 'https://mybusiness.googleapis.com/v4/accounts/111/locations/9001/localPosts';
const GBP_CREDENTIALS = ['client_id' => 'gb-id', 'client_secret' => 'gb-secret-0123'];

function gbpLocation(string $id, string $title, array $extra = []): array
{
    return [
        'name' => "locations/{$id}",
        'title' => $title,
        'storefrontAddress' => ['addressLines' => ['12 Jalan Ampang'], 'locality' => 'Kuala Lumpur', 'regionCode' => 'MY'],
        'metadata' => ['mapsUri' => "https://maps.google.com/maps?cid={$id}", 'placeId' => "place-{$id}", 'hasVoiceOfMerchant' => true],
        'websiteUri' => 'https://kopi.example.my',
        ...$extra,
    ];
}

function gbpError(int $status, string $code, string $message = 'Refused.', array $details = []): array
{
    return ['error' => ['code' => $status, 'message' => $message, 'status' => $code, 'details' => $details]];
}

function gbpPost(array $extra = []): array
{
    return [
        'name' => 'accounts/111/locations/9001/localPosts/5550001',
        'languageCode' => 'en',
        'summary' => 'Fresh beans are in.',
        'topicType' => 'STANDARD',
        'state' => 'LIVE',
        'createTime' => now()->toIso8601ZuluString(),
        'searchUrl' => 'https://local.google.com/place?id=9001&use=posts&lpsid=5550001',
        ...$extra,
    ];
}

beforeEach(function () {
    [$this->user, $this->team] = $this->workspace();
    $this->enableConnector('google_business', GBP_CREDENTIALS);
    Http::preventStrayRequests();

    $this->gbp = app(GoogleBusinessConnector::class);

    $this->channel = fn (array $attributes = []) => $this->channelWithTokens($this->team, 'google_business', new TokenSet(
        accessToken: 'ya29.gbp',
        refreshToken: '1//gbp-refresh',
        expiresAt: CarbonImmutable::now()->addHour(),
        refreshable: true,
    ), ['external_id' => '9001', 'kind' => 'location', 'name' => 'Kopi Ada, Ampang', 'metadata' => ['account' => 'accounts/111', 'location' => 'locations/9001'], ...$attributes]);

    $this->post = fn (string $type = 'update', array $options = [], array $media = [], string $text = 'Fresh beans are in.') => new PublishRequest('pt_1', $text, $media, $options, $type);
    $this->photo = fn (string $mime = 'image/jpeg', ?int $width = 1200, ?int $height = 900, int $size = 300_000) => $this->file($mime, 'PHOTO', $width, $height, size: $size);
    $this->event = ['event_title' => 'Latte art night', 'event_start' => '2026-12-05T19:00', 'event_end' => '2026-12-05T22:30'];
});

/*
| Connecting
*/
it('returns every location of every account the login manages as a candidate', function () {
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.fresh', 'refresh_token' => '1//refresh', 'expires_in' => 3599, 'scope' => 'https://www.googleapis.com/auth/business.manage']),
        GBP_ACCOUNTS.'*' => Http::response(['accounts' => [
            ['name' => 'accounts/111', 'accountName' => 'Ada Lovelace', 'type' => 'PERSONAL'],
            ['name' => 'accounts/222', 'accountName' => 'Kopi Ada Group', 'type' => 'LOCATION_GROUP'],
        ]]),
        GBP_INFO.'/accounts/111/locations*' => Http::sequence()
            ->push(['locations' => [gbpLocation('9001', 'Kopi Ada, Ampang')], 'nextPageToken' => 'NEXT'])
            ->push(['locations' => [gbpLocation('9002', 'Kopi Ada, Bangsar', ['storefrontAddress' => null])]]),
        GBP_INFO.'/accounts/222/locations*' => Http::response(['locations' => [
            // Also reachable through the personal account: shown once.
            gbpLocation('9001', 'Kopi Ada, Ampang'),
            gbpLocation('9003', 'Kopi Ada, Penang'),
            gbpLocation('9004', 'Kopi Ada, closed branch', ['metadata' => ['isDisabled' => true]]),
        ]]),
    ]);

    $accounts = $this->gbp->finish($this->attempt('google_business', GBP_CREDENTIALS), ['code' => 'auth-code']);

    expect(array_map(fn ($account) => $account->profile->externalId, $accounts))->toBe(['9001', '9002', '9003'])
        ->and(array_unique(array_map(fn ($account) => $account->kind, $accounts)))->toBe(['location'])
        ->and($accounts[0]->profile->name)->toBe('Kopi Ada, Ampang')
        // The address tells branches apart on the "choose accounts" screen.
        ->and($accounts[0]->profile->handle)->toBe('12 Jalan Ampang, Kuala Lumpur')
        ->and($accounts[1]->profile->handle)->toBeNull()
        ->and($accounts[0]->profile->profileUrl)->toBe('https://maps.google.com/maps?cid=9001')
        ->and($accounts[0]->profile->metadata)->toMatchArray(['account' => 'accounts/111', 'account_name' => 'Ada Lovelace', 'location' => 'locations/9001', 'place_id' => 'place-9001', 'verified' => true])
        // Each location remembers the account its posts go through.
        ->and($accounts[2]->profile->metadata['account'])->toBe('accounts/222')
        // One Google grant for all of them.
        ->and($accounts[2]->tokens->accessToken)->toBe('ya29.fresh')
        ->and($accounts[2]->tokens->refreshToken)->toBe('1//refresh')
        ->and($accounts[0]->scopes)->toBe(['https://www.googleapis.com/auth/business.manage']);

    $locations = $this->requestsTo('/accounts/111/locations');

    expect($locations[0]['readMask'])->toBe('name,title,storefrontAddress,metadata,websiteUri')
        ->and($locations[0]->header('Authorization')[0])->toBe('Bearer ya29.fresh')
        ->and($locations[1]['pageToken'])->toBe('NEXT');
});

it('says what is missing when the login manages nothing', function (array $accounts, array $locations, string $message) {
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.fresh', 'expires_in' => 3599]),
        GBP_ACCOUNTS.'*' => Http::response(['accounts' => $accounts]),
        GBP_INFO.'/*' => Http::response(['locations' => $locations]),
    ]);

    try {
        $this->gbp->finish($this->attempt('google_business', GBP_CREDENTIALS), ['code' => 'auth-code']);
        $this->fail('No error.');
    } catch (InvalidInput $e) {
        expect($e->reason)->toBe('no_account')->and($e->getMessage())->toContain($message);
    }
})->with([
    'no account' => [[], [], 'does not manage any Business Profile'],
    'an account without locations' => [[['name' => 'accounts/111']], [], 'manages no Business Profile location yet'],
]);

it('reports a Google project without API access as our own problem, not the person\'s', function (array $body, int $status) {
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.fresh', 'expires_in' => 3599]),
        GBP_ACCOUNTS.'*' => Http::response($body, $status),
    ]);

    try {
        $this->gbp->finish($this->attempt('google_business', GBP_CREDENTIALS), ['code' => 'auth-code']);
        $this->fail('No error.');
    } catch (AppCredentialsError $e) {
        expect($e->kind)->toBe(ErrorKind::AppCredentials)->and($e->getMessage())->toContain('has not approved Zenister');
    }
})->with([
    'API switched off' => [gbpError(403, 'PERMISSION_DENIED', 'My Business Account Management API has not been used in project 123 before or it is disabled.', [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'SERVICE_DISABLED']]), 403],
    'access never granted: a quota of zero' => [gbpError(429, 'RESOURCE_EXHAUSTED', "Quota exceeded for quota metric 'Requests' and limit 'Requests per minute'.", [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'RATE_LIMIT_EXCEEDED', 'metadata' => ['quota_limit_value' => '0']]]), 429],
]);

it('checks health by reading the location, and asks for a reconnect when the login lost it', function () {
    Http::fake([GBP_INFO.'/locations/9001*' => Http::sequence()
        ->push(gbpLocation('9001', 'Kopi Ada, Ampang (new sign)'))
        ->push(gbpError(404, 'NOT_FOUND'), 404)]);

    $ctx = $this->contextFor(($this->channel)());
    $profile = $this->gbp->health($ctx);

    expect($profile->name)->toBe('Kopi Ada, Ampang (new sign)')
        ->and($profile->externalId)->toBe('9001')
        // The account the channel posts through is kept.
        ->and($profile->metadata['account'])->toBe('accounts/111');

    expect(fn () => $this->gbp->health($ctx))->toThrow(AuthExpired::class, 'no longer managed');
});

it('does not revoke the Google grant on disconnect, because other locations share it', function () {
    Http::fake();

    $this->gbp->revoke($this->contextFor(($this->channel)()));

    Http::assertNothingSent();
});

/*
| Manifest and validation
*/
it('describes what it publishes', function () {
    $manifest = $this->gbp->manifest()->toArray();

    expect(array_column($manifest['post_types'], 'key'))->toBe(['update', 'event', 'offer'])
        ->and($manifest['post_types'][0])->toMatchArray(['text_max' => 1500, 'text_required' => true, 'media_max' => 1])
        ->and($manifest['post_types'][1]['text_required'])->toBeFalse()
        ->and(array_column($manifest['options'], 'name'))->toBe(['cta_type', 'cta_url', 'event_title', 'event_start', 'event_end', 'coupon_code', 'redeem_url', 'terms', 'language_code'])
        ->and(array_column($manifest['options'][0]['choices'], 'value'))->toBe(['BOOK', 'ORDER', 'SHOP', 'LEARN_MORE', 'SIGN_UP', 'CALL'])
        ->and($manifest['options'][3]['type'])->toBe('datetime');
});

it('refuses what Google would refuse, before anything is scheduled', function (Closure $request, string $class, string $reason, ?string $field) {
    try {
        $this->gbp->plan($request->call($this));
    } catch (ConnectorException $e) {
        expect($e)->toBeInstanceOf($class)->and($e->reason)->toBe($reason)->and($e->field)->toBe($field);

        return;
    }

    $this->fail('The plan was accepted.');
})->with([
    'an update without text' => [fn () => ($this->post)(text: '  '), InvalidInput::class, 'text_required', 'text'],
    'text over 1500' => [fn () => ($this->post)(text: str_repeat('a', 1501)), InvalidInput::class, 'text_too_long', 'text'],
    'an event without a title' => [fn () => ($this->post)('event', [...$this->event, 'event_title' => '']), InvalidInput::class, 'option_required', 'options.event_title'],
    'an event title over 58' => [fn () => ($this->post)('event', [...$this->event, 'event_title' => str_repeat('t', 59)]), InvalidInput::class, 'option_invalid', 'options.event_title'],
    'an event without a start' => [fn () => ($this->post)('event', ['event_title' => 'Night', 'event_end' => '2026-12-05']), InvalidInput::class, 'option_required', 'options.event_start'],
    'an offer without an end' => [fn () => ($this->post)('offer', ['event_title' => 'Sale', 'event_start' => '2026-12-05']), InvalidInput::class, 'option_required', 'options.event_end'],
    'an end before the start' => [fn () => ($this->post)('event', [...$this->event, 'event_end' => '2026-12-05T18:00']), InvalidInput::class, 'option_invalid', 'options.event_end'],
    'a date that does not exist' => [fn () => ($this->post)('event', [...$this->event, 'event_start' => '2026-02-30']), InvalidInput::class, 'option_invalid', 'options.event_start'],
    'a time that does not exist' => [fn () => ($this->post)('event', [...$this->event, 'event_start' => '2026-12-05T25:00']), InvalidInput::class, 'option_invalid', 'options.event_start'],
    'a button without its link' => [fn () => ($this->post)(options: ['cta_type' => 'BOOK']), InvalidInput::class, 'option_required', 'options.cta_url'],
    'a link without a button' => [fn () => ($this->post)(options: ['cta_url' => 'https://kopi.example.my/book']), InvalidInput::class, 'option_required', 'options.cta_type'],
    'a button link that is not a link' => [fn () => ($this->post)(options: ['cta_type' => 'ORDER', 'cta_url' => 'kopi.example.my']), InvalidInput::class, 'option_invalid', 'options.cta_url'],
    'an unknown button' => [fn () => ($this->post)(options: ['cta_type' => 'DONATE']), InvalidInput::class, 'option_invalid', 'options.cta_type'],
    'a button on an offer' => [fn () => ($this->post)('offer', [...$this->event, 'cta_type' => 'CALL']), InvalidInput::class, 'option_invalid', 'options.cta_type'],
    'a coupon on an update' => [fn () => ($this->post)(options: ['coupon_code' => 'KOPI10']), InvalidInput::class, 'option_invalid', 'post_type'],
    'a coupon code over 58' => [fn () => ($this->post)('offer', [...$this->event, 'coupon_code' => str_repeat('C', 59)]), InvalidInput::class, 'option_invalid', 'options.coupon_code'],
    'a language that is not a code' => [fn () => ($this->post)(options: ['language_code' => 'English']), InvalidInput::class, 'option_invalid', 'options.language_code'],
    'two photos' => [fn () => ($this->post)(media: [($this->photo)(), ($this->photo)()]), InvalidInput::class, 'too_many_media', 'media'],
    'a GIF' => [fn () => ($this->post)(media: [($this->photo)('image/gif')]), InvalidInput::class, 'media_type_not_supported', 'media'],
    'a photo over 5 MB' => [fn () => ($this->post)(media: [($this->photo)(size: 6 * 1024 * 1024)]), InvalidInput::class, 'media_too_large', 'media'],
    'a photo under 10 KB' => [fn () => ($this->post)(media: [($this->photo)(size: 4000)]), InvalidInput::class, 'media_too_small', 'media'],
    'a photo under 250 pixels' => [fn () => ($this->post)(media: [($this->photo)(width: 240, height: 800)]), InvalidInput::class, 'media_dimensions', 'media'],
    'a video' => [fn () => ($this->post)(media: [$this->file('video/mp4', 'V', size: 300_000)]), NotImplementedYet::class, 'not_implemented', null],
    'a post type it does not have' => [fn () => ($this->post)('alert'), NotImplementedYet::class, 'not_implemented', null],
]);

it('plans one step that must never run twice', function () {
    $steps = $this->gbp->plan(($this->post)())->steps;

    expect($steps)->toHaveCount(1)
        ->and($steps[0]->key)->toBe('create_local_post')
        ->and($steps[0]->repeatable)->toBeFalse();
});

/*
| Posting
*/
it('posts an update with a photo Google fetches and a button', function () {
    Http::fake([GBP_POSTS => Http::response(gbpPost())]);

    $request = ($this->post)(options: ['cta_type' => 'ORDER', 'cta_url' => 'https://kopi.example.my/order', 'language_code' => 'ms'], media: [($this->photo)()]);
    $result = $this->runPlan($this->gbp, $request, $this->contextFor(($this->channel)()));

    expect($result->status)->toBe(StepResult::PUBLISHED)
        ->and($result->externalId)->toBe('accounts/111/locations/9001/localPosts/5550001')
        ->and($result->url)->toBe('https://local.google.com/place?id=9001&use=posts&lpsid=5550001')
        ->and($result->data)->toBe(['state' => 'LIVE']);

    $sent = $this->requestsTo('/localPosts', 'POST')->sole();

    expect($sent->url())->toBe(GBP_POSTS)
        ->and($sent->header('Authorization')[0])->toBe('Bearer ya29.gbp')
        ->and($sent->data())->toBe([
            'languageCode' => 'ms',
            'topicType' => 'STANDARD',
            'summary' => 'Fresh beans are in.',
            'media' => [['mediaFormat' => 'PHOTO', 'sourceUrl' => 'https://media.zenister.test/med_1']],
            'callToAction' => ['actionType' => 'ORDER', 'url' => 'https://kopi.example.my/order'],
        ]);
});

it('posts an event with its hours, and a "Call now" button without a link', function () {
    Http::fake([GBP_POSTS => Http::response(gbpPost(['topicType' => 'EVENT']))]);

    $this->runPlan($this->gbp, ($this->post)('event', [...$this->event, 'cta_type' => 'CALL'], text: ''), $this->contextFor(($this->channel)()));

    expect($this->requestsTo('/localPosts', 'POST')->sole()->data())->toBe([
        'languageCode' => 'en',
        'topicType' => 'EVENT',
        'callToAction' => ['actionType' => 'CALL'],
        'event' => [
            'title' => 'Latte art night',
            'schedule' => [
                'startDate' => ['year' => 2026, 'month' => 12, 'day' => 5],
                'endDate' => ['year' => 2026, 'month' => 12, 'day' => 5],
                'startTime' => ['hours' => 19, 'minutes' => 0, 'seconds' => 0, 'nanos' => 0],
                'endTime' => ['hours' => 22, 'minutes' => 30, 'seconds' => 0, 'nanos' => 0],
            ],
        ],
    ]);
});

it('posts an offer for whole days with its coupon, link and terms', function () {
    Http::fake([GBP_POSTS => Http::response(gbpPost(['topicType' => 'OFFER']))]);

    $this->runPlan($this->gbp, ($this->post)('offer', [
        'event_title' => '10% off beans', 'event_start' => '2026-12-01', 'event_end' => '2026-12-07',
        'coupon_code' => 'KOPI10', 'redeem_url' => 'https://kopi.example.my/redeem', 'terms' => 'One per customer.',
    ], text: 'This week only.'), $this->contextFor(($this->channel)()));

    $sent = $this->requestsTo('/localPosts', 'POST')->sole()->data();

    expect($sent['topicType'])->toBe('OFFER')
        ->and($sent['summary'])->toBe('This week only.')
        // No time of day: Google takes the dates alone.
        ->and($sent['event'])->toBe(['title' => '10% off beans', 'schedule' => [
            'startDate' => ['year' => 2026, 'month' => 12, 'day' => 1],
            'endDate' => ['year' => 2026, 'month' => 12, 'day' => 7],
        ]])
        ->and($sent['offer'])->toBe(['couponCode' => 'KOPI10', 'redeemOnlineUrl' => 'https://kopi.example.my/redeem', 'termsConditions' => 'One per customer.'])
        ->and($sent)->not->toHaveKey('callToAction');
});

it('counts a post Google is still reviewing as posted, and a rejected one as refused', function () {
    Http::fake([GBP_POSTS => Http::sequence()
        ->push(gbpPost(['state' => 'PROCESSING', 'searchUrl' => null]))
        ->push(gbpPost(['state' => 'REJECTED']))]);

    $ctx = $this->contextFor(($this->channel)());
    $result = $this->runPlan($this->gbp, ($this->post)(), $ctx);

    expect($result->status)->toBe(StepResult::PUBLISHED)->and($result->data)->toBe(['state' => 'PROCESSING'])->and($result->url)->toBeNull();

    expect(fn () => $this->runPlan($this->gbp, ($this->post)(), $ctx))->toThrow(PermanentError::class, 'content policy');
});

it('does not hand Google an address it cannot reach', function () {
    Http::fake();

    $local = new PublishMedia('med_l', 'http://127.0.0.1:8090/media/file/w1/abc.jpg', 'image/jpeg', 300_000, width: 800, height: 800);

    expect(fn () => $this->runPlan($this->gbp, ($this->post)(media: [$local]), $this->contextFor(($this->channel)())))
        ->toThrow(AppCredentialsError::class, 'public HTTPS address');

    Http::assertNothingSent();
});

it('classifies what Google answers', function (array $body, int $status, string $class, ?string $reason, ?string $message = null) {
    Http::fake([GBP_POSTS => Http::response($body, $status, ['Retry-After' => '90'])]);

    try {
        $this->runPlan($this->gbp, ($this->post)(), $this->contextFor(($this->channel)()));
    } catch (ConnectorException $e) {
        expect($e)->toBeInstanceOf($class)->and($e->reason)->toBe($reason);

        if ($message !== null) {
            expect($e->getMessage())->toContain($message);
        }

        return;
    }

    $this->fail('No error.');
})->with([
    'expired token' => [gbpError(401, 'UNAUTHENTICATED'), 401, AuthExpired::class, 'token_revoked'],
    'quota for the minute' => [gbpError(429, 'RESOURCE_EXHAUSTED', 'Quota exceeded.', [['reason' => 'RATE_LIMIT_EXCEEDED', 'metadata' => ['quota_limit_value' => '300']]]), 429, QuotaExceeded::class, 'quota_exceeded'],
    'location may not post' => [gbpError(403, 'PERMISSION_DENIED', 'The caller does not have permission'), 403, PermanentError::class, 'permission_missing', 'location is verified'],
    'API not approved' => [gbpError(403, 'PERMISSION_DENIED', 'Google My Business API has not been used in project 1 before or it is disabled.'), 403, AppCredentialsError::class, 'app_credentials'],
    'invalid post, with Google\'s own words' => [gbpError(400, 'INVALID_ARGUMENT', 'Request contains an invalid argument.', [['errorDetails' => [['code' => 3, 'field' => 'summary', 'message' => 'Summary contains a phone number.']]]]), 400, PermanentError::class, 'platform_rejected', 'Summary contains a phone number.'],
    'location gone' => [gbpError(404, 'NOT_FOUND'), 404, PermanentError::class, 'not_found'],
    'server error' => [gbpError(503, 'UNAVAILABLE'), 503, TransientError::class, 'platform_unavailable'],
]);

it('waits as long as Google asks when the quota is used up', function () {
    Http::fake([GBP_POSTS => Http::response(gbpError(429, 'RESOURCE_EXHAUSTED'), 429, ['Retry-After' => '90'])]);

    try {
        $this->runPlan($this->gbp, ($this->post)(), $this->contextFor(($this->channel)()));
        $this->fail('No error.');
    } catch (QuotaExceeded $e) {
        expect($e->retryAfter)->toBe(90)->and($e->kind)->toBe(ErrorKind::RateLimited);
    }
});

it('needs the account the location posts through', function () {
    Http::fake();

    $ctx = $this->contextFor(($this->channel)(['metadata' => ['location' => 'locations/9001']]));

    expect(fn () => $this->runPlan($this->gbp, ($this->post)(), $ctx))->toThrow(AuthExpired::class, 'Reconnect');
});

/*
| A lost answer
*/
it('finds the post it made when the answer was lost, and says "not there" when it was never made', function () {
    $this->freezeSecond();
    $ctx = $this->contextFor(($this->channel)());
    $request = ($this->post)();
    $step = new Step('create_local_post', false, ['started_at' => now()->toIso8601String()]);

    Http::fake([GBP_POSTS.'*' => Http::sequence()
        ->push(['localPosts' => [
            // Someone else's newer post, the one we made, and an older one with the same words.
            gbpPost(['name' => 'accounts/111/locations/9001/localPosts/5550009', 'summary' => 'Closed on Monday.', 'createTime' => now()->addSeconds(20)->toIso8601ZuluString()]),
            gbpPost(['createTime' => now()->addSeconds(2)->toIso8601ZuluString()]),
            gbpPost(['name' => 'accounts/111/locations/9001/localPosts/5540000', 'createTime' => now()->subDays(3)->toIso8601ZuluString()]),
        ]])
        ->push(['localPosts' => [
            gbpPost(['name' => 'accounts/111/locations/9001/localPosts/5540000', 'createTime' => now()->subDays(3)->toIso8601ZuluString()]),
        ]])
        ->push(gbpError(503, 'UNAVAILABLE'), 503)]);

    $found = $this->gbp->reconcile($step, $request, $ctx, new Checkpoint);

    expect($found->status)->toBe(StepResult::PUBLISHED)
        ->and($found->externalId)->toBe('accounts/111/locations/9001/localPosts/5550001');

    // Only an older post with the same words: ours was never made, it is safe to create it.
    expect($this->gbp->reconcile($step, $request, $ctx, new Checkpoint)->status)->toBe(StepResult::ABSENT);

    // Google cannot be asked: the error goes up and nothing is created blindly.
    expect(fn () => $this->gbp->reconcile($step, $request, $ctx, new Checkpoint))->toThrow(TransientError::class);

    expect($this->requestsTo('/localPosts', 'POST'))->toHaveCount(0)
        ->and($this->requestsTo('/localPosts', 'GET')[0]['pageSize'])->toEqual(20);
});

it('posts once through the engine even when the first answer never arrives', function () {
    $this->freezeSecond();
    $this->fakeMedia();
    config(['publishing.jitter' => 0]);
    $channel = ($this->channel)();
    $creates = 0;

    Http::fake(function (Request $request) use (&$creates) {
        if ($request->method() === 'POST') {
            // Google made the post, but the connection dropped before the answer.
            $creates++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        }

        return Http::response(['localPosts' => $creates > 0 ? [gbpPost(['createTime' => now()->toIso8601ZuluString()])] : []]);
    });

    $photo = $this->media->add($this->team, 'image/jpeg', 300_000, 'PHOTO', width: 1200, height: 900);
    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Fresh beans are in.', extra: [
        'targets' => [['channel_id' => $channel->id, 'post_type' => 'update', 'options' => ['cta_type' => 'LEARN_MORE', 'cta_url' => 'https://kopi.example.my']]],
        'media' => [['media_id' => $photo]],
    ]);
    $this->makeDue($post);
    $this->tick();

    // Nobody knows yet: it will be looked at again, the step stays "started".
    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying)
        ->and(PublishStep::query()->where('post_target_id', $this->target($post)->id)->sole()->status)->toBe(PublishStep::STARTED);

    $this->travel(2)->minutes();
    $this->tick();

    $row = $this->target($post);

    expect($row->status)->toBe(PostTargetStatus::Published)
        ->and($row->external_id)->toBe('accounts/111/locations/9001/localPosts/5550001')
        ->and($row->external_url)->toContain('lpsid=5550001')
        // The post was created exactly once.
        ->and($creates)->toBe(1);
});

it('refuses an event without dates when scheduling, through the real validator', function () {
    $this->fakeMedia();
    $channel = ($this->channel)();

    $this->scheduled($this->user, $this->team, [$channel], text: 'Come by', extra: [
        'targets' => [['channel_id' => $channel->id, 'post_type' => 'event', 'options' => ['event_title' => 'Open day']]],
    ]);
})->throws(PostValidationFailed::class);

/*
| Deleting
*/
it('deletes a local post by its full name and nothing else', function () {
    Http::fake(['https://mybusiness.googleapis.com/v4/*' => Http::response([])]);
    $ctx = $this->contextFor(($this->channel)());

    $this->gbp->delete('accounts/111/locations/9001/localPosts/5550001', $ctx);

    $delete = $this->requestsTo('/localPosts/', 'DELETE')->sole();

    expect($delete->url())->toBe('https://mybusiness.googleapis.com/v4/accounts/111/locations/9001/localPosts/5550001');

    expect(fn () => $this->gbp->delete('accounts/111/locations/9001', $ctx))->toThrow(InvalidInput::class)
        ->and(fn () => $this->gbp->delete('../../v1/accounts', $ctx))->toThrow(InvalidInput::class)
        ->and($this->requestsTo('googleapis.com', 'DELETE'))->toHaveCount(1);
});
