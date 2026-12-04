<?php

use App\Connectors\Exceptions\AppCredentialsError;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Exceptions\RestartPlan;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Connectors\TikTok\TikTokConnector;
use App\Enums\PostTargetStatus;
use App\Exceptions\Posts\PostValidationFailed;
use App\Models\PublishStep;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Channels\RunsPublishers;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class, RunsPublishers::class);

const TT_API = 'https://open.tiktokapis.com/v2';
const TT_UPLOAD = 'https://open-upload.tiktokapis.com/video/?upload_id=67890&upload_token=Xza123';
const TT_CREATOR = [
    'creator_avatar_url' => 'https://lf16-tt4d.tiktokcdn.com/ada.jpeg',
    'creator_username' => 'ada.films',
    'creator_nickname' => 'Ada',
    'privacy_level_options' => ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'SELF_ONLY'],
    'comment_disabled' => false,
    'duet_disabled' => false,
    'stitch_disabled' => true,
    'max_video_post_duration_sec' => 300,
];

function ttOk(array $data = []): array
{
    return ['data' => $data, 'error' => ['code' => 'ok', 'message' => '', 'log_id' => '202611250001']];
}

function ttError(string $code, string $message = ''): array
{
    return ['data' => [], 'error' => ['code' => $code, 'message' => $message, 'log_id' => '202611250002']];
}

/**
 * A stand-in for TikTok's Content Posting API. It keeps the bytes it was
 * sent in `$server` and answers like the real thing: 206 for a chunk, 201
 * for the last one, 416 with what it holds when a chunk does not follow on.
 *
 * @param  array<string, mixed>  $answers  Fixed answers for: creator, init, photo, status, chunk (Closure(Request, ArrayObject): ?Response).
 */
function fakeTikTok(ArrayObject $server, array $answers = []): void
{
    $server['bytes'] ??= '';
    $server['inits'] ??= 0;
    $server['size'] ??= 0;

    $give = fn (mixed $answer, Request $request) => $answer instanceof ResponseSequence ? $answer($request) : $answer;

    Http::fake(function (Request $request) use ($server, $answers, $give) {
        $url = $request->url();

        if ($url === TT_API.'/post/publish/creator_info/query/') {
            return $give($answers['creator'] ?? Http::response(ttOk(TT_CREATOR)), $request);
        }

        if ($url === TT_API.'/post/publish/video/init/') {
            $server['inits']++;
            $server['size'] = (int) ($request['source_info']['video_size'] ?? 0);

            return $give($answers['init'] ?? Http::response(ttOk(['publish_id' => 'v_pub_file~v2-1.123', 'upload_url' => TT_UPLOAD])), $request);
        }

        if ($url === TT_API.'/post/publish/content/init/') {
            $server['inits']++;

            return $give($answers['photo'] ?? Http::response(ttOk(['publish_id' => 'p_pub_url~v2.456'])), $request);
        }

        if ($url === TT_API.'/post/publish/status/fetch/') {
            if (isset($answers['status'])) {
                return $give($answers['status'], $request);
            }

            return Http::response(ttOk(strlen($server['bytes']) >= $server['size'] && $server['size'] > 0
                // The raw body, so the 64-bit post ID arrives exactly as TikTok sends it.
                ? ['status' => 'PUBLISH_COMPLETE', 'uploaded_bytes' => strlen($server['bytes']), 'publicaly_available_post_id' => [7436112233445566778]]
                : ['status' => 'PROCESSING_UPLOAD', 'uploaded_bytes' => strlen($server['bytes'])]));
        }

        if ($request->method() === 'PUT' && $url === TT_UPLOAD) {
            if (isset($answers['chunk']) && ($answer = $answers['chunk']($request, $server)) !== null) {
                return $answer;
            }

            preg_match('~^bytes (\d+)-(\d+)/(\d+)$~', $request->header('Content-Range')[0] ?? '', $m);

            if ($m === [] || (int) $m[1] !== strlen($server['bytes'])) {
                $held = strlen($server['bytes']);

                return Http::response('', 416, ['Content-Range' => $held > 0 ? 'bytes 0-'.($held - 1).'/'.$server['size'] : 'bytes */'.$server['size']]);
            }

            if (strlen($request->body()) !== (int) $m[2] - (int) $m[1] + 1) {
                return Http::response('', 400);
            }

            $server['bytes'] .= $request->body();

            return Http::response('', strlen($server['bytes']) >= (int) $m[3] ? 201 : 206);
        }

        return Http::response(ttError('invalid_param', "Unexpected call to {$url}"), 418);
    });
}

beforeEach(function () {
    [$this->user, $this->team] = $this->workspace();
    Http::preventStrayRequests();

    $this->tiktok = app(TikTokConnector::class);
    $this->server = new ArrayObject;
    // Ten bytes in chunks of four: two chunks, the last one carries six.
    $this->bytes = 'AAAABBBBCC';
    config(['publishing.upload.chunk_bytes' => 4]);

    $this->setUpApp = function (bool $audited = true) {
        $this->enableConnector('tiktok', ['client_key' => 'tt-key', 'client_secret' => 'tt-secret-0123', 'audited' => $audited]);
    };

    $this->channel = fn (array $attributes = []) => $this->channelWithTokens($this->team, 'tiktok', new TokenSet(
        accessToken: 'act.tiktok-access',
        refreshToken: 'rft.tiktok-refresh',
        expiresAt: CarbonImmutable::now()->addDay(),
        refreshable: true,
    ), ['external_id' => 'open-id-ada', 'name' => 'Ada', 'handle' => '@ada.films', 'metadata' => ['username' => 'ada.films'], ...$attributes]);

    $this->video = fn (array $options = [], ?int $width = 1080, ?int $height = 1920, ?int $durationMs = 30_000, array $probe = ['video_codec' => 'h264', 'frame_rate' => 30.0], string $mime = 'video/mp4', string $text = 'Behind the scenes #bts') => new PublishRequest(
        'pt_1', $text, [$this->file($mime, $this->bytes, $width, $height, $durationMs, $probe)], ['privacy_level' => 'PUBLIC_TO_EVERYONE', ...$options], 'video',
    );

    $this->photos = fn (array $options = [], ?array $media = null, string $text = 'Three looks') => new PublishRequest(
        'pt_2', $text,
        $media ?? [$this->file('image/jpeg', 'J1', 1080, 1350, id: 'med_a'), $this->file('image/webp', 'W2', 1080, 1920, id: 'med_b')],
        ['privacy_level' => 'SELF_ONLY', ...$options], 'photo',
    );
});

/*
| Connecting, health, the creator's own rules
*/
it('connects an account and reads its name, @handle and posting rules', function () {
    ($this->setUpApp)();

    Http::fake([
        TT_API.'/oauth/token/' => Http::response(['access_token' => 'act.new', 'refresh_token' => 'rft.new', 'expires_in' => 86400, 'refresh_expires_in' => 31536000, 'open_id' => 'open-id-ada', 'scope' => 'user.info.basic,video.publish,video.upload']),
        TT_API.'/user/info/*' => Http::response(['data' => ['user' => ['open_id' => 'open-id-ada', 'union_id' => 'union-1', 'display_name' => 'Ada', 'avatar_url' => 'https://p16.tiktokcdn.com/ada.jpeg']], 'error' => ['code' => 'ok']]),
        TT_API.'/post/publish/creator_info/query/' => Http::response(ttOk(TT_CREATOR)),
    ]);

    $accounts = $this->tiktok->finish($this->attempt('tiktok', ['client_key' => 'tt-key', 'client_secret' => 'tt-secret-0123']), ['code' => 'auth-code']);

    expect($accounts)->toHaveCount(1)
        ->and($accounts[0]->profile->externalId)->toBe('open-id-ada')
        ->and($accounts[0]->profile->name)->toBe('Ada')
        ->and($accounts[0]->profile->handle)->toBe('@ada.films')
        ->and($accounts[0]->profile->profileUrl)->toBe('https://www.tiktok.com/@ada.films')
        ->and($accounts[0]->profile->metadata)->toMatchArray(['username' => 'ada.films', 'max_video_post_duration_sec' => 300, 'privacy_level_options' => TT_CREATOR['privacy_level_options']])
        ->and($accounts[0]->tokens->refreshToken)->toBe('rft.new')
        ->and($accounts[0]->scopes)->toBe(['user.info.basic', 'video.publish', 'video.upload']);

    // The creator info call carries an empty JSON object, not an empty array.
    expect($this->requestsTo('creator_info')->sole()->body())->toBe('{}');
});

it('still reads the profile when the posting rules cannot be read, but not with a dead token', function () {
    ($this->setUpApp)();
    $user = Http::response(['data' => ['user' => ['open_id' => 'open-id-ada', 'display_name' => 'Ada']], 'error' => ['code' => 'ok']]);

    Http::fake([TT_API.'/user/info/*' => $user, TT_API.'/post/publish/creator_info/query/' => Http::response(ttError('spam_risk_too_many_posts'))]);

    $ctx = $this->contextFor(($this->channel)());
    $profile = $this->tiktok->health($ctx);

    expect($profile->name)->toBe('Ada')->and($profile->handle)->toBeNull();

    Http::swap(new Factory);
    Http::fake([TT_API.'/user/info/*' => $user, TT_API.'/post/publish/creator_info/query/' => Http::response(ttError('access_token_invalid'), 401)]);

    expect(fn () => $this->tiktok->health($ctx))->toThrow(AuthExpired::class);
});

it('offers only "Only me" until the app is marked as audited', function () {
    ($this->setUpApp)(audited: false);
    fakeTikTok($this->server);
    $ctx = $this->contextFor(($this->channel)());

    expect($this->tiktok->resources('privacy_levels', $ctx))->toBe([['id' => 'SELF_ONLY', 'name' => 'Only me', 'available' => true]]);

    $info = $this->tiktok->resources('creator_info', $ctx)[0];

    expect($info)->toMatchArray(['username' => 'ada.films', 'audited' => false, 'stitch_disabled' => true, 'max_video_post_duration_sec' => 300])
        ->and($info['notice'])->toContain('has not audited')
        ->and(array_column($info['privacy_levels'], 'available', 'id'))->toBe(['PUBLIC_TO_EVERYONE' => false, 'MUTUAL_FOLLOW_FRIENDS' => false, 'SELF_ONLY' => true]);
});

it('offers what the creator allows once the app is audited', function () {
    ($this->setUpApp)();
    fakeTikTok($this->server);
    $ctx = $this->contextFor(($this->channel)());

    expect(array_column($this->tiktok->resources('privacy_levels', $ctx), 'name', 'id'))->toBe([
        'PUBLIC_TO_EVERYONE' => 'Everyone', 'MUTUAL_FOLLOW_FRIENDS' => 'Friends (followers you follow back)', 'SELF_ONLY' => 'Only me',
    ])->and($this->tiktok->resources('creator_info', $ctx)[0]['notice'])->toBeNull()
        ->and($this->tiktok->resources('boards', $ctx))->toBe([]);
});

/*
| Manifest and validation
*/
it('describes what it publishes', function () {
    ($this->setUpApp)();
    $manifest = $this->tiktok->manifest()->toArray();

    expect(array_column($manifest['post_types'], 'key'))->toBe(['video', 'photo'])
        ->and($manifest['post_types'][0])->toMatchArray(['text_max' => 2200, 'media_min' => 1, 'media_max' => 1])
        ->and($manifest['post_types'][1])->toMatchArray(['text_max' => 4000, 'media_min' => 1, 'media_max' => 35])
        ->and($manifest['options'][0])->toMatchArray(['name' => 'privacy_level', 'type' => 'resource', 'resource' => 'privacy_levels', 'required' => true])
        ->and($manifest['options'][0]['help'])->toContain('Only me')
        ->and($manifest['connect_help'])->toContain('Only me')
        ->and($manifest['features']['deletePost'])->toBeFalse();
});

it('refuses what TikTok would refuse, from what the media library measured', function (Closure $request, string $class, string $reason, ?string $field) {
    ($this->setUpApp)();

    try {
        $this->tiktok->plan($request->call($this));
    } catch (ConnectorException $e) {
        expect($e)->toBeInstanceOf($class)->and($e->reason)->toBe($reason)->and($e->field)->toBe($field);

        return;
    }

    $this->fail('The plan was accepted.');
})->with([
    'no audience' => [fn () => ($this->video)(['privacy_level' => null]), InvalidInput::class, 'option_required', 'options.privacy_level'],
    'unknown audience' => [fn () => ($this->video)(['privacy_level' => 'EVERYBODY']), InvalidInput::class, 'option_invalid', 'options.privacy_level'],
    'paid partnership posted privately' => [fn () => ($this->video)(['privacy_level' => 'SELF_ONLY', 'brand_content' => true]), InvalidInput::class, 'option_invalid', 'options.privacy_level'],
    'a switch that is not on or off' => [fn () => ($this->video)(['allow_duet' => 'yes']), InvalidInput::class, 'option_invalid', 'options.allow_duet'],
    'video over ten minutes' => [fn () => ($this->video)(durationMs: 601_000), InvalidInput::class, 'media_too_long', 'media'],
    'video too small' => [fn () => ($this->video)(width: 320, height: 240), InvalidInput::class, 'media_dimensions', 'media'],
    'video too wide' => [fn () => ($this->video)(width: 5120, height: 2880), InvalidInput::class, 'media_dimensions', 'media'],
    '15 frames per second' => [fn () => ($this->video)(probe: ['video_codec' => 'h264', 'frame_rate' => 15.0]), InvalidInput::class, 'media_frame_rate', 'media'],
    '120 frames per second' => [fn () => ($this->video)(probe: ['video_codec' => 'hevc', 'frame_rate' => 119.88]), InvalidInput::class, 'media_frame_rate', 'media'],
    'a codec TikTok does not read' => [fn () => ($this->video)(probe: ['video_codec' => 'prores', 'frame_rate' => 25.0]), InvalidInput::class, 'media_codec', 'media'],
    'cover outside the video' => [fn () => ($this->video)(['video_cover_timestamp_ms' => 31_000]), InvalidInput::class, 'option_invalid', 'options.video_cover_timestamp_ms'],
    'a photo in a video post' => [fn () => new PublishRequest('pt', '', [$this->file('image/jpeg')], ['privacy_level' => 'SELF_ONLY'], 'video'), InvalidInput::class, 'media_type_not_supported', 'media'],
    'a PNG photo' => [fn () => ($this->photos)(media: [$this->file('image/png', 'P', 800, 800)]), InvalidInput::class, 'media_type_not_supported', 'media.0'],
    'a photo larger than 1080p' => [fn () => ($this->photos)(media: [$this->file('image/jpeg', 'J', 1080, 1350), $this->file('image/jpeg', 'J', 3000, 2000, id: 'med_b')]), InvalidInput::class, 'media_dimensions', 'media.1'],
    'a photo over 20 MB' => [fn () => ($this->photos)(media: [$this->file('image/jpeg', 'J', 1080, 1350, size: 21 * 1024 * 1024)]), InvalidInput::class, 'media_too_large', 'media.0'],
    '36 photos' => [fn () => ($this->photos)(media: array_map(fn (int $i) => $this->file('image/jpeg', 'J', 1080, 1350, id: "med_{$i}"), range(1, 36))), InvalidInput::class, 'too_many_media', 'media'],
    'a video in a photo post' => [fn () => ($this->photos)(media: [$this->file('video/mp4')]), InvalidInput::class, 'media_type_not_supported', 'media'],
    'photo title over 90' => [fn () => ($this->photos)(['title' => str_repeat('t', 91)]), InvalidInput::class, 'option_invalid', 'options.title'],
    'cover photo that is not there' => [fn () => ($this->photos)(['photo_cover_index' => 2]), InvalidInput::class, 'option_invalid', 'options.photo_cover_index'],
    'a draft for the TikTok inbox' => [fn () => ($this->video)(['mode' => 'inbox']), NotImplementedYet::class, 'not_implemented', null],
    'a post type it does not have' => [fn () => new PublishRequest('pt', 'x', [], ['privacy_level' => 'SELF_ONLY'], 'feed'), NotImplementedYet::class, 'not_implemented', null],
]);

it('accepts a video whose facts are unknown, and plans stable steps', function () {
    ($this->setUpApp)();

    // No ffprobe on the server: nothing to check against, TikTok decides after the upload.
    $unknown = ($this->video)(width: null, height: null, durationMs: null, probe: []);
    $keys = fn (PublishRequest $request) => array_map(fn ($step) => $step->key, $this->tiktok->plan($request)->steps);

    expect($keys($unknown))->toHaveCount(3)
        ->and($keys(($this->video)()))->toBe($keys(($this->video)()))
        ->and($keys(($this->video)())[0])->toStartWith('video:init:')
        ->and($keys(($this->video)())[1])->toStartWith('video:upload:')
        ->and($keys(($this->video)())[2])->toStartWith('status:')
        // An edited caption is a new upload.
        ->and($keys(($this->video)(text: 'Another caption')))->not->toBe($keys(($this->video)()));

    $photo = $this->tiktok->plan(($this->photos)())->steps;

    // A photo post starts the moment TikTok has the addresses: that step must never run twice.
    expect(array_map(fn ($step) => $step->repeatable, $photo))->toBe([false, true])
        ->and($photo[0]->key)->toStartWith('photo:init:');
});

/*
| Video
*/
it('posts a video: asks the creator rules, opens the upload, sends the chunks in order and waits for TikTok', function () {
    ($this->setUpApp)();

    $server = $this->server;
    fakeTikTok($server);

    $request = ($this->video)(['allow_comment' => true, 'allow_duet' => true, 'allow_stitch' => true, 'brand_organic' => true, 'is_aigc' => true, 'video_cover_timestamp_ms' => 1500]);
    $result = $this->runPlan($this->tiktok, $request, $this->contextFor(($this->channel)()));

    expect($result->status)->toBe(StepResult::PUBLISHED)
        // A 64-bit ID, kept exact.
        ->and($result->externalId)->toBe('7436112233445566778')
        ->and($result->url)->toBe('https://www.tiktok.com/@ada.films/video/7436112233445566778')
        ->and($result->data)->toBe(['publish_id' => 'v_pub_file~v2-1.123', 'post_id' => '7436112233445566778'])
        ->and($server['bytes'])->toBe('AAAABBBBCC')
        ->and($server['inits'])->toBe(1);

    $init = $this->requestsTo('/video/init/')->sole();

    expect($init->header('Authorization')[0])->toBe('Bearer act.tiktok-access')
        ->and($init->header('Content-Type')[0])->toBe('application/json; charset=UTF-8')
        ->and(json_decode($init->body(), true))->toBe([
            'post_info' => [
                'title' => 'Behind the scenes #bts',
                'privacy_level' => 'PUBLIC_TO_EVERYONE',
                'disable_comment' => false,
                'disable_duet' => false,
                // Asked for, but the creator has Stitch switched off.
                'disable_stitch' => true,
                'video_cover_timestamp_ms' => 1500,
                'brand_content_toggle' => false,
                'brand_organic_toggle' => true,
                'is_aigc' => true,
            ],
            // 10 bytes in chunks of 4: two chunks, the last one takes the rest.
            'source_info' => ['source' => 'FILE_UPLOAD', 'video_size' => 10, 'chunk_size' => 4, 'total_chunk_count' => 2],
        ]);

    $puts = $this->requestsTo('open-upload.tiktokapis.com', 'PUT');

    expect($puts->map(fn (Request $put) => [$put->header('Content-Range')[0], $put->body()])->all())->toBe([
        ['bytes 0-3/10', 'AAAA'],
        ['bytes 4-9/10', 'BBBBCC'],
    ])->and($puts[0]->header('Content-Type')[0])->toBe('video/mp4')
        // The upload address is a capability of its own: our token does not go there.
        ->and($puts[0]->hasHeader('Authorization'))->toBeFalse();

    // Creator rules are read before the post, as TikTok requires.
    expect(Http::recorded()->map(fn (array $pair) => basename(rtrim((string) parse_url($pair[0]->url(), PHP_URL_PATH), '/')))->all())
        ->toBe(['query', 'init', 'fetch', 'video', 'video', 'fetch']);
});

it('switches every interaction off unless it was switched on, and sends one chunk for a small file', function () {
    ($this->setUpApp)();
    config(['publishing.upload.chunk_bytes' => null]);
    fakeTikTok($this->server);

    $this->runPlan($this->tiktok, ($this->video)(['privacy_level' => 'SELF_ONLY'], text: ''), $this->contextFor(($this->channel)()));

    expect(json_decode($this->requestsTo('/video/init/')->sole()->body(), true))->toBe([
        'post_info' => ['privacy_level' => 'SELF_ONLY', 'disable_comment' => true, 'disable_duet' => true, 'disable_stitch' => true, 'brand_content_toggle' => false, 'brand_organic_toggle' => false],
        'source_info' => ['source' => 'FILE_UPLOAD', 'video_size' => 10, 'chunk_size' => 10, 'total_chunk_count' => 1],
    ])->and($this->requestsTo('open-upload.tiktokapis.com', 'PUT')->sole()->header('Content-Range')[0])->toBe('bytes 0-9/10');
});

it('waits while TikTok processes, and keeps the publish ID for a private post that gets no post ID', function () {
    ($this->setUpApp)();
    $server = $this->server;

    fakeTikTok($server, ['status' => Http::sequence()
        ->push(ttOk(['status' => 'PROCESSING_UPLOAD', 'uploaded_bytes' => 0]))
        ->push(ttOk(['status' => 'PROCESSING_UPLOAD', 'uploaded_bytes' => 10]))
        ->push(ttOk(['status' => 'PROCESSING_UPLOAD', 'uploaded_bytes' => 10]))
        ->push(ttOk(['status' => 'PUBLISH_COMPLETE', 'uploaded_bytes' => 10, 'publicaly_available_post_id' => []]))]);

    $request = ($this->video)(['privacy_level' => 'SELF_ONLY']);
    $ctx = $this->contextFor(($this->channel)());

    // The engine's view: the status step says "come back in five seconds" and lets go of the worker.
    $first = $this->runPlan($this->tiktok, $request, $ctx, maxWaits: 0);

    expect($first->status)->toBe(StepResult::WAIT)->and($first->waitSeconds)->toBe(5);

    $result = $this->runPlan($this->tiktok, $request, $ctx, $this->checkpoint);

    expect($result->status)->toBe(StepResult::PUBLISHED)
        ->and($result->externalId)->toBe('v_pub_file~v2-1.123')
        ->and($result->url)->toBeNull()
        ->and($server['inits'])->toBe(1)
        ->and($this->requestsTo('open-upload.tiktokapis.com', 'PUT'))->toHaveCount(2);
});

it('refuses a public post before calling TikTok while the app is not audited', function () {
    ($this->setUpApp)(audited: false);
    fakeTikTok($this->server);
    $ctx = $this->contextFor(($this->channel)());

    try {
        $this->runPlan($this->tiktok, ($this->video)(), $ctx);
        $this->fail('No error.');
    } catch (InvalidInput $e) {
        expect($e->reason)->toBe('app_not_audited')
            ->and($e->field)->toBe('options.privacy_level')
            ->and($e->getMessage())->toContain('Only me');
    }

    Http::assertNothingSent();

    // "Only me" goes through.
    expect($this->runPlan($this->tiktok, ($this->video)(['privacy_level' => 'SELF_ONLY']), $ctx)->status)->toBe(StepResult::PUBLISHED);
});

it('holds the post against the creator rules of the moment', function () {
    ($this->setUpApp)();
    $ctx = $this->contextFor(($this->channel)());

    // A private account has no "Everyone".
    fakeTikTok($this->server, ['creator' => Http::response(ttOk([...TT_CREATOR, 'privacy_level_options' => ['FOLLOWER_OF_CREATOR', 'MUTUAL_FOLLOW_FRIENDS', 'SELF_ONLY']]))]);

    expect(fn () => $this->runPlan($this->tiktok, ($this->video)(), $ctx))
        ->toThrow(InvalidInput::class, 'cannot post to "Everyone". It allows: Followers, Friends (followers you follow back), Only me.');

    Http::swap(new Factory);
    fakeTikTok($this->server, ['creator' => Http::response(ttOk([...TT_CREATOR, 'max_video_post_duration_sec' => 60]))]);

    expect(fn () => $this->runPlan($this->tiktok, ($this->video)(durationMs: 61_000), $ctx))
        ->toThrow(InvalidInput::class, 'can post videos up to 1 min 0 s');

    expect($this->server['inits'])->toBe(0);
});

it('resumes an upload from the bytes TikTok holds, without opening a second one', function () {
    ($this->setUpApp)();
    // A first worker sent the first chunk and died.
    $this->server['bytes'] = 'AAAA';
    $this->server['size'] = 10;
    fakeTikTok($this->server);

    $request = ($this->video)();
    $steps = $this->tiktok->plan($request)->steps;
    $done = (new Checkpoint)->with($steps[0]->key, ['publish_id' => 'v_pub_file~v2-1.123', 'upload_url' => TT_UPLOAD, 'video_size' => 10, 'chunk_size' => 4, 'total_chunks' => 2]);

    $result = $this->runPlan($this->tiktok, $request, $this->contextFor(($this->channel)()), $done);

    expect($result->status)->toBe(StepResult::PUBLISHED)
        ->and($this->server['bytes'])->toBe('AAAABBBBCC')
        ->and($this->server['inits'])->toBe(0)
        ->and($this->requestsTo('open-upload.tiktokapis.com', 'PUT')->sole()->header('Content-Range')[0])->toBe('bytes 4-9/10')
        ->and($this->requestsTo('creator_info'))->toHaveCount(0);
});

it('sends nothing again when every byte had arrived before the worker died', function () {
    ($this->setUpApp)();
    $this->server['bytes'] = 'AAAABBBBCC';
    $this->server['size'] = 10;
    fakeTikTok($this->server);

    $request = ($this->video)();
    $steps = $this->tiktok->plan($request)->steps;
    $done = (new Checkpoint)->with($steps[0]->key, ['publish_id' => 'v_pub_file~v2-1.123', 'upload_url' => TT_UPLOAD, 'video_size' => 10, 'chunk_size' => 4, 'total_chunks' => 2]);

    $result = $this->runPlan($this->tiktok, $request, $this->contextFor(($this->channel)()), $done);

    expect($result->status)->toBe(StepResult::PUBLISHED)
        ->and($this->requestsTo('open-upload.tiktokapis.com'))->toHaveCount(0)
        ->and($this->server['inits'])->toBe(0);
});

it('lines up again when TikTok says a chunk does not follow on (416)', function () {
    ($this->setUpApp)();
    $server = $this->server;
    $server['bytes'] = 'AAAA';
    $server['size'] = 10;

    // The status call is behind: it still says nothing arrived.
    fakeTikTok($server, ['status' => Http::sequence()
        ->push(ttOk(['status' => 'PROCESSING_UPLOAD', 'uploaded_bytes' => 0]))
        ->push(ttOk(['status' => 'PUBLISH_COMPLETE', 'uploaded_bytes' => 10, 'publicaly_available_post_id' => [1]]))]);

    $request = ($this->video)();
    $steps = $this->tiktok->plan($request)->steps;
    $done = (new Checkpoint)->with($steps[0]->key, ['publish_id' => 'v_pub_file~v2-1.123', 'upload_url' => TT_UPLOAD, 'video_size' => 10, 'chunk_size' => 4, 'total_chunks' => 2]);

    $this->runPlan($this->tiktok, $request, $this->contextFor(($this->channel)()), $done);

    expect($server['bytes'])->toBe('AAAABBBBCC')
        ->and($this->requestsTo('open-upload.tiktokapis.com', 'PUT')->map(fn (Request $put) => $put->header('Content-Range')[0])->all())
        ->toBe(['bytes 0-3/10', 'bytes 4-9/10']);
});

it('lets go of the worker after its time window and goes on in the next run', function () {
    ($this->setUpApp)();
    config(['publishing.upload.slice_seconds' => 0, 'publishing.upload.chunk_bytes' => 3]);
    fakeTikTok($this->server);

    $request = ($this->video)();
    $ctx = $this->contextFor(($this->channel)());
    $steps = $this->tiktok->plan($request)->steps;
    $done = new Checkpoint;
    $done = $done->with($steps[0]->key, $this->tiktok->run($steps[0], $request, $ctx, $done)->data);

    // 10 bytes in chunks of 3: three chunks (3, 3, 4), one per run.
    expect($done->get($steps[0]->key))->toMatchArray(['chunk_size' => 3, 'total_chunks' => 3])
        ->and($this->tiktok->run($steps[1], $request, $ctx, $done)->status)->toBe(StepResult::WAIT)
        ->and($this->server['bytes'])->toBe('AAA')
        ->and($this->tiktok->run($steps[1], $request, $ctx, $done)->status)->toBe(StepResult::WAIT)
        ->and($this->server['bytes'])->toBe('AAAABB')
        ->and($this->tiktok->run($steps[1], $request, $ctx, $done)->status)->toBe(StepResult::DONE)
        ->and($this->server['bytes'])->toBe('AAAABBBBCC')
        ->and($this->server['inits'])->toBe(1);
});

it('says the upload is lost when its address expired, and treats a failed chunk as temporary', function () {
    ($this->setUpApp)();
    $ctx = $this->contextFor(($this->channel)());

    fakeTikTok($this->server, ['chunk' => fn () => Http::response('', 403)]);

    try {
        $this->runPlan($this->tiktok, ($this->video)(), $ctx);
        $this->fail('No error.');
    } catch (PermanentError $e) {
        // A video upload that died can be started again: the engine is told from which step.
        expect($e)->toBeInstanceOf(RestartPlan::class)
            ->and($e->fromStep)->toStartWith('video:init:')
            ->and($e->reason)->toBe('upload_session_lost')
            ->and($e->getMessage())->toContain('Nothing was posted. Try again.');
    }

    Http::swap(new Factory);
    fakeTikTok($this->server, ['chunk' => fn () => Http::response('', 502)]);

    expect(fn () => $this->runPlan($this->tiktok, ($this->video)(), $ctx))->toThrow(TransientError::class);
});

it('reports why TikTok dropped a post it had accepted', function (string $failReason, string $class, ?string $reason, string $message) {
    ($this->setUpApp)();
    fakeTikTok($this->server, ['status' => Http::sequence()
        ->push(ttOk(['status' => 'PROCESSING_UPLOAD', 'uploaded_bytes' => 10]))
        ->push(ttOk(['status' => 'FAILED', 'fail_reason' => $failReason]))]);

    try {
        $this->runPlan($this->tiktok, ($this->video)(), $this->contextFor(($this->channel)()));
        $this->fail('No error.');
    } catch (ConnectorException $e) {
        expect($e)->toBeInstanceOf($class)->and($e->reason)->toBe($reason)->and($e->getMessage())->toContain($message);
    }
})->with([
    ['frame_rate_check_failed', PermanentError::class, 'media_rejected', '23 to 60 frames'],
    ['duration_check_failed', PermanentError::class, 'media_rejected', 'length'],
    ['file_format_check_failed', PermanentError::class, 'media_rejected', 'file format'],
    ['spam_risk_text', PermanentError::class, 'platform_rejected', 'caption'],
    ['spam_risk_too_many_posts', PermanentError::class, 'platform_rejected', 'limit for today'],
    ['auth_removed', AuthExpired::class, 'token_revoked', 'Reconnect'],
    ['internal', RestartPlan::class, 'upload_session_lost', 'Nothing was posted. Try again.'],
]);

it('classifies what TikTok answers', function (array $body, int $status, string $class, ?string $reason) {
    ($this->setUpApp)();
    fakeTikTok($this->server, ['init' => Http::response($body, $status)]);

    try {
        $this->runPlan($this->tiktok, ($this->video)(), $this->contextFor(($this->channel)()));
    } catch (ConnectorException $e) {
        expect($e)->toBeInstanceOf($class)->and($e->reason)->toBe($reason);

        return;
    }

    $this->fail('No error.');
})->with([
    'expired token' => [ttError('access_token_invalid'), 401, AuthExpired::class, 'token_revoked'],
    'posting not granted' => [ttError('scope_not_authorized'), 401, AuthExpired::class, 'permission_missing'],
    'rate limit' => [ttError('rate_limit_exceeded'), 429, RateLimited::class, 'rate_limited'],
    'daily cap of the account' => [ttError('spam_risk_too_many_posts'), 403, RateLimited::class, 'rate_limited'],
    'daily cap of the app' => [ttError('reached_active_user_cap'), 403, RateLimited::class, 'rate_limited'],
    'unaudited app, as TikTok says it' => [ttError('unaudited_client_can_only_post_to_private_accounts'), 403, InvalidInput::class, 'app_not_audited'],
    'audience not allowed' => [ttError('privacy_level_option_mismatch'), 403, InvalidInput::class, 'option_invalid'],
    'banned account' => [ttError('spam_risk_user_banned_from_posting'), 403, PermanentError::class, 'platform_rejected'],
    'bad parameter' => [ttError('invalid_param', 'title is too long'), 400, PermanentError::class, 'platform_rejected'],
    'refusal with HTTP 200' => [ttError('spam_risk_user_banned_from_posting'), 200, PermanentError::class, 'platform_rejected'],
    'server error' => [ttError('internal_error'), 500, TransientError::class, 'platform_unavailable'],
]);

/*
| Photos
*/
it('posts photos by handing TikTok their addresses', function () {
    ($this->setUpApp)();
    fakeTikTok($this->server, ['status' => Http::response(ttOk(['status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => [7436000000000000001]]))]);

    $request = ($this->photos)(['privacy_level' => 'PUBLIC_TO_EVERYONE', 'title' => 'Autumn', 'photo_cover_index' => 1, 'auto_add_music' => true, 'allow_comment' => true, 'is_aigc' => true]);
    $result = $this->runPlan($this->tiktok, $request, $this->contextFor(($this->channel)()));

    expect($result->externalId)->toBe('7436000000000000001')
        ->and($result->url)->toBe('https://www.tiktok.com/@ada.films/photo/7436000000000000001')
        ->and(json_decode($this->requestsTo('/content/init/')->sole()->body(), true))->toBe([
            'media_type' => 'PHOTO',
            'post_mode' => 'DIRECT_POST',
            'post_info' => [
                'title' => 'Autumn',
                'description' => 'Three looks',
                'privacy_level' => 'PUBLIC_TO_EVERYONE',
                'disable_comment' => false,
                'auto_add_music' => true,
                'brand_content_toggle' => false,
                'brand_organic_toggle' => false,
            ],
            'source_info' => [
                'source' => 'PULL_FROM_URL',
                'photo_cover_index' => 1,
                'photo_images' => ['https://media.zenister.test/med_a', 'https://media.zenister.test/med_b'],
            ],
            'is_aigc' => true,
        ]);
});

it('cannot tell whether a photo post happened when the answer was lost, and never asks twice', function () {
    ($this->setUpApp)();
    $request = ($this->photos)();
    $step = $this->tiktok->plan($request)->steps[0];

    expect($this->tiktok->reconcile($step, $request, $this->contextFor(($this->channel)()), new Checkpoint))->toBeNull();
});

it('reports storage TikTok cannot fetch from as a problem of our own setup', function () {
    ($this->setUpApp)();
    $ctx = $this->contextFor(($this->channel)());

    fakeTikTok($this->server, ['photo' => Http::response(ttError('url_ownership_unverified'), 403)]);

    expect(fn () => $this->runPlan($this->tiktok, ($this->photos)(), $ctx))->toThrow(AppCredentialsError::class, 'verified the domain');

    // The local disk in development: not an address TikTok can reach.
    $local = new PublishMedia('med_l', 'http://127.0.0.1:8090/media/file/w1/abc.jpg', 'image/jpeg', 100, width: 800, height: 800);
    $before = $this->requestsTo('/content/init/')->count();

    expect(fn () => $this->runPlan($this->tiktok, ($this->photos)(media: [$local]), $ctx))->toThrow(AppCredentialsError::class, 'public HTTPS address')
        ->and($this->requestsTo('/content/init/')->count())->toBe($before);
});

it('says deleting is not possible instead of pretending', function () {
    ($this->setUpApp)();

    $this->tiktok->delete('7436112233445566778', $this->contextFor(($this->channel)()));
})->throws(NotImplementedYet::class, 'TikTok has no API for it');

/*
| Through the engine
*/
it('publishes a video through the engine in several runs, opening one upload and posting once', function () {
    ($this->setUpApp)();
    $this->fakeMedia();
    config(['publishing.jitter' => 0, 'publishing.upload.slice_seconds' => 0]);
    $channel = ($this->channel)();
    fakeTikTok($this->server);

    $video = $this->media->add($this->team, 'video/mp4', 10, $this->bytes, width: 1080, height: 1920, durationMs: 20_000, probe: ['video_codec' => 'h264', 'frame_rate' => 30.0]);
    $slow = $this->media->add($this->team, 'video/mp4', 10, $this->bytes, width: 1080, height: 1920, durationMs: 20_000, probe: ['video_codec' => 'h264', 'frame_rate' => 12.0]);
    $extra = fn (string $media, array $options) => ['targets' => [['channel_id' => $channel->id, 'post_type' => 'video', 'options' => $options]], 'media' => [['media_id' => $media]]];

    // Refused while scheduling: no audience chosen, and a frame rate TikTok does not take.
    expect(fn () => $this->scheduled($this->user, $this->team, [$channel], text: 'Clip', extra: $extra($video, [])))->toThrow(PostValidationFailed::class)
        ->and(fn () => $this->scheduled($this->user, $this->team, [$channel], text: 'Clip', extra: $extra($slow, ['privacy_level' => 'SELF_ONLY'])))->toThrow(PostValidationFailed::class);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Clip', extra: $extra($video, ['privacy_level' => 'PUBLIC_TO_EVERYONE']));
    $this->makeDue($post);
    $this->tick();

    // One chunk went out, then the worker was let go.
    expect($this->target($post)->status)->toBe(PostTargetStatus::Processing)
        ->and($this->server['bytes'])->toBe('AAAA');

    for ($run = 0; $run < 5 && $this->target($post)->status !== PostTargetStatus::Published; $run++) {
        $this->travel(6)->seconds();
        $this->tick();
    }

    $row = $this->target($post);

    expect($row->status)->toBe(PostTargetStatus::Published)
        ->and($row->external_id)->toBe('7436112233445566778')
        ->and($row->external_url)->toBe('https://www.tiktok.com/@ada.films/video/7436112233445566778')
        ->and($this->server['bytes'])->toBe('AAAABBBBCC')
        ->and($this->server['inits'])->toBe(1)
        ->and(PublishStep::query()->where('post_target_id', $row->id)->where('status', PublishStep::SUCCEEDED)->count())->toBe(3);
});
