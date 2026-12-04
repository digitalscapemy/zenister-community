<?php

use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\QuotaExceeded;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Exceptions\RestartPlan;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Connectors\YouTube\YouTubeConnector;
use App\Enums\ChannelStatus;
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

const YT_API = 'https://www.googleapis.com/youtube/v3';
const YT_UPLOAD = 'https://www.googleapis.com/upload/youtube/v3';
const YT_SESSION = 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&upload_id=SESSION-1';
const YT_CHUNK = 262144;
const YT_OPTIONS = ['title' => 'Launch day', 'privacy' => 'public', 'made_for_kids' => false];

/**
 * A stand-in for YouTube's resumable upload and the calls around it. It
 * keeps what it received in `$server` and answers like the real protocol:
 * 308 with a Range while bytes are missing, the video once it has them all.
 *
 * @param  array<string, mixed>  $answers  Fixed answers for: session, thumbnail, status, chunk (a Closure(Request, ArrayObject): ?Response).
 */
function fakeYouTube(ArrayObject $server, array $answers = []): void
{
    $server['bytes'] ??= '';
    $server['sessions'] ??= 0;
    $server['videos'] ??= 0;

    Http::fake(function (Request $request) use ($server, $answers) {
        $url = $request->url();

        if ($request->method() === 'POST' && str_starts_with($url, YT_UPLOAD.'/videos?uploadType=resumable&part=')) {
            $server['sessions']++;

            return $answers['session'] ?? Http::response('', 200, ['Location' => YT_SESSION]);
        }

        if ($request->method() === 'PUT' && $url === YT_SESSION) {
            $range = $request->header('Content-Range')[0] ?? '';

            if (preg_match('~^bytes (\d+)-(\d+)/(\d+)$~', $range, $m)) {
                if (isset($answers['chunk']) && ($answer = $answers['chunk']($request, $server)) !== null) {
                    return $answer;
                }

                // Bytes must follow on what is already there, and be as long as the range says.
                if ((int) $m[1] !== strlen($server['bytes']) || strlen($request->body()) !== (int) $m[2] - (int) $m[1] + 1) {
                    return Http::response(['error' => ['message' => 'Invalid Content-Range']], 400);
                }

                $server['bytes'] .= $request->body();
            } elseif (! preg_match('~^bytes \*/(\d+)$~', $range, $m)) {
                return Http::response(['error' => ['message' => 'Missing Content-Range']], 400);
            }

            if (strlen($server['bytes']) >= (int) end($m)) {
                $server['videos'] += isset($server['finished']) ? 0 : 1;
                $server['finished'] = true;

                return Http::response(['kind' => 'youtube#video', 'id' => 'VID-9xQ'], 201);
            }

            return Http::response('', 308, strlen($server['bytes']) > 0 ? ['Range' => 'bytes=0-'.(strlen($server['bytes']) - 1)] : []);
        }

        if (str_starts_with($url, YT_UPLOAD.'/thumbnails/set')) {
            return $answers['thumbnail'] ?? Http::response(['items' => [['default' => ['url' => 'https://i.ytimg.com/x.jpg']]]]);
        }

        if (str_starts_with($url, YT_API.'/videos?')) {
            $status = $answers['status'] ?? Http::response(['items' => [['id' => 'VID-9xQ', 'status' => ['uploadStatus' => 'uploaded', 'privacyStatus' => 'public']]]]);

            return $status instanceof ResponseSequence ? $status($request) : $status;
        }

        return Http::response(['error' => ['message' => "Unexpected call to {$url}"]], 418);
    });
}

function ytError(string $reason, int $status = 403, string $message = 'Refused.'): array
{
    return ['error' => ['code' => $status, 'message' => $message, 'errors' => [['domain' => 'youtube', 'reason' => $reason, 'message' => $message]]]];
}

beforeEach(function () {
    [$this->user, $this->team] = $this->workspace();
    $this->enableConnector('youtube', ['client_id' => 'yt-id', 'client_secret' => 'yt-secret-0123']);
    Http::preventStrayRequests();

    $this->youtube = app(YouTubeConnector::class);
    $this->server = new ArrayObject;

    // Three chunks: two full ones and a rest.
    $this->bytes = str_repeat('0123456789abcdef', (int) (YT_CHUNK / 16) * 2).str_repeat('z', 1000);
    config(['publishing.upload.chunk_bytes' => YT_CHUNK]);

    $this->channel = fn (array $attributes = []) => $this->channelWithTokens($this->team, 'youtube', new TokenSet(
        accessToken: 'yt-access',
        refreshToken: 'yt-refresh',
        expiresAt: CarbonImmutable::now()->addHour(),
        refreshable: true,
    ), ['external_id' => 'UC-ada', 'kind' => 'channel', 'name' => 'Ada Films', 'scopes' => ['https://www.googleapis.com/auth/youtube.upload', 'https://www.googleapis.com/auth/youtube.readonly'], ...$attributes]);

    $this->video = fn (array $options = [], string $type = 'video', array $extraMedia = [], string $text = 'What we built this year.', ?int $width = 1920, ?int $height = 1080, ?int $durationMs = 95_000) => new PublishRequest(
        'pt_1',
        $text,
        [$this->file('video/mp4', $this->bytes, $width, $height, $durationMs, ['video_codec' => 'h264', 'frame_rate' => 30.0, 'has_audio' => true]), ...$extraMedia],
        [...YT_OPTIONS, ...$options],
        $type,
    );
});

/*
| Connecting
*/
it('returns every channel of the Google login as a candidate, across pages', function () {
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.fresh', 'refresh_token' => '1//refresh', 'expires_in' => 3599, 'scope' => 'https://www.googleapis.com/auth/youtube.upload https://www.googleapis.com/auth/youtube.readonly']),
        YT_API.'/channels*' => Http::sequence()
            ->push(['items' => [
                ['id' => 'UC-ada', 'snippet' => ['title' => 'Ada Films', 'customUrl' => '@adafilms', 'thumbnails' => ['default' => ['url' => 'https://yt3.ggpht.com/ada.jpg']]]],
            ], 'nextPageToken' => 'PAGE-2'])
            ->push(['items' => [
                ['id' => 'UC-brand', 'snippet' => ['title' => 'Ada Studio']],
            ]]),
    ]);

    $accounts = $this->youtube->finish($this->attempt('youtube', ['client_id' => 'yt-id', 'client_secret' => 'yt-secret-0123']), ['code' => 'auth-code']);

    expect($accounts)->toHaveCount(2)
        ->and(array_map(fn ($account) => $account->profile->externalId, $accounts))->toBe(['UC-ada', 'UC-brand'])
        ->and($accounts[0]->kind)->toBe('channel')
        ->and($accounts[0]->profile->name)->toBe('Ada Films')
        ->and($accounts[0]->profile->handle)->toBe('@adafilms')
        ->and($accounts[0]->profile->profileUrl)->toBe('https://www.youtube.com/@adafilms')
        ->and($accounts[1]->profile->profileUrl)->toBe('https://www.youtube.com/channel/UC-brand')
        // One Google grant: every candidate carries the same tokens.
        ->and($accounts[1]->tokens->accessToken)->toBe('ya29.fresh')
        ->and($accounts[1]->tokens->refreshToken)->toBe('1//refresh')
        ->and($accounts[0]->scopes)->toContain('https://www.googleapis.com/auth/youtube.upload');

    expect($this->requestsTo('/channels')[1]['pageToken'])->toBe('PAGE-2');
});

it('says so when the Google login has no YouTube channel', function () {
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.fresh', 'expires_in' => 3599]),
        YT_API.'/channels*' => Http::response(['items' => []]),
    ]);

    $this->youtube->finish($this->attempt('youtube', ['client_id' => 'yt-id', 'client_secret' => 'yt-secret-0123']), ['code' => 'auth-code']);
})->throws(InvalidInput::class, 'no YouTube channel');

it('checks health against the channel it was connected as', function () {
    Http::fake([YT_API.'/channels*' => Http::response(['items' => [['id' => 'UC-ada', 'snippet' => ['title' => 'Ada Films (renamed)']]]])]);

    expect($this->youtube->health($this->contextFor(($this->channel)()))->name)->toBe('Ada Films (renamed)');

    $other = $this->contextFor(($this->channel)(['external_id' => 'UC-someone-else']));

    expect(fn () => $this->youtube->health($other))->toThrow(AuthExpired::class, 'no longer manages');
});

it('does not revoke the Google grant on disconnect, because other channels share it', function () {
    Http::fake();

    $this->youtube->revoke($this->contextFor(($this->channel)()));

    Http::assertNothingSent();
});

/*
| Manifest and validation
*/
it('describes what it publishes', function () {
    $manifest = $this->youtube->manifest()->toArray();

    expect(array_column($manifest['post_types'], 'key'))->toBe(['video', 'short'])
        ->and($manifest['post_types'][0])->toMatchArray(['text_max' => 5000, 'count_by' => 'bytes', 'media_min' => 1, 'media_max' => 2])
        ->and(array_column($manifest['options'], 'name'))->toBe(['title', 'privacy', 'made_for_kids', 'tags', 'category_id', 'notify_subscribers', 'embeddable', 'license', 'contains_synthetic_media'])
        ->and(collect($manifest['options'])->where('required', true)->pluck('name')->all())->toBe(['title', 'privacy', 'made_for_kids'])
        ->and($manifest['features']['deletePost'])->toBeTrue();
});

it('refuses what YouTube would refuse, before anything is scheduled', function (Closure $request, string $class, string $reason, ?string $field) {
    try {
        $this->youtube->plan($request->call($this));
    } catch (ConnectorException $e) {
        expect($e)->toBeInstanceOf($class)
            ->and($e->reason)->toBe($reason)
            ->and($e->field)->toBe($field);

        return;
    }

    $this->fail('The plan was accepted.');
})->with([
    'no title' => [fn () => ($this->video)(['title' => '  ']), InvalidInput::class, 'option_required', 'options.title'],
    'title over 100' => [fn () => ($this->video)(['title' => str_repeat('a', 101)]), InvalidInput::class, 'option_invalid', 'options.title'],
    'angle bracket in the title' => [fn () => ($this->video)(['title' => 'A <b> title']), InvalidInput::class, 'option_invalid', 'options.title'],
    'angle bracket in the description' => [fn () => ($this->video)(text: 'see <here>'), InvalidInput::class, 'text_invalid', 'text'],
    'no privacy' => [fn () => ($this->video)(['privacy' => null]), InvalidInput::class, 'option_required', 'options.privacy'],
    'unknown privacy' => [fn () => ($this->video)(['privacy' => 'friends']), InvalidInput::class, 'option_required', 'options.privacy'],
    'made for kids not answered' => [fn () => ($this->video)(['made_for_kids' => null]), InvalidInput::class, 'option_required', 'options.made_for_kids'],
    'tags over 500' => [fn () => ($this->video)(['tags' => array_map(fn (int $i) => "two words {$i}", range(1, 50))]), InvalidInput::class, 'option_invalid', 'options.tags'],
    'unknown licence' => [fn () => ($this->video)(['license' => 'mit']), InvalidInput::class, 'option_invalid', 'options.license'],
    'category that is not a number' => [fn () => ($this->video)(['category_id' => 'music']), InvalidInput::class, 'option_invalid', 'options.category_id'],
    'two videos' => [fn () => ($this->video)(extraMedia: [$this->file('video/mp4', 'x', id: 'med_2')]), InvalidInput::class, 'media_type_not_supported', 'media'],
    'thumbnail that is a GIF' => [fn () => ($this->video)(extraMedia: [$this->file('image/gif', 'x', id: 'med_2')]), InvalidInput::class, 'media_type_not_supported', 'media'],
    'thumbnail over 2 MB' => [fn () => ($this->video)(extraMedia: [$this->file('image/png', 'x', size: 3 * 1024 * 1024, id: 'med_2')]), InvalidInput::class, 'media_too_large', 'media'],
    'a landscape Short' => [fn () => ($this->video)(type: 'short'), InvalidInput::class, 'media_aspect_ratio', 'media'],
    'a Short over three minutes' => [fn () => ($this->video)(type: 'short', width: 1080, height: 1920, durationMs: 181_000), InvalidInput::class, 'media_too_long', 'media'],
    'playlist' => [fn () => ($this->video)(['playlist_id' => 'PL123']), NotImplementedYet::class, 'not_implemented', null],
    'scheduling on YouTube' => [fn () => ($this->video)(['publish_at' => '2026-12-01T10:00:00Z']), NotImplementedYet::class, 'not_implemented', null],
    'a post type it does not have' => [fn () => ($this->video)(type: 'feed'), NotImplementedYet::class, 'not_implemented', null],
]);

it('accepts a vertical three-minute Short, and a Short whose shape is unknown', function () {
    expect($this->youtube->plan(($this->video)(type: 'short', width: 1080, height: 1920, durationMs: 180_000))->steps)->toHaveCount(3)
        // No ffprobe on the server: nothing to check against, YouTube decides.
        ->and($this->youtube->plan(($this->video)(type: 'short', width: null, height: null, durationMs: null))->steps)->toHaveCount(3);
});

it('counts tags the way YouTube does', function () {
    // 500 exactly: 49 commas + 41 tags of 11 = 451 ... built to land on the limit.
    $tags = [...array_fill(0, 45, 'abcdefghij'), 'two words'];   // 45 * 10 + (9 + 2) + 45 commas = 506

    expect(fn () => $this->youtube->plan(($this->video)(['tags' => array_unique($tags)])))->not->toThrow(InvalidInput::class);

    $unique = array_map(fn (int $i) => sprintf('tag-%05d', $i), range(1, 46));   // 46 * 9 + 45 = 459
    $this->youtube->plan(($this->video)(['tags' => $unique]));

    $over = array_map(fn (int $i) => sprintf('tag %05d', $i), range(1, 46));    // each 9 + 2 quotes: 46 * 11 + 45 = 551

    expect(fn () => $this->youtube->plan(($this->video)(['tags' => $over])))->toThrow(InvalidInput::class, '500');
});

it('plans the same steps for the same post and new ones once the post changes', function () {
    $keys = fn (PublishRequest $request) => array_map(fn ($step) => $step->key, $this->youtube->plan($request)->steps);

    $first = $keys(($this->video)());

    expect($first)->toBe($keys(($this->video)()))
        ->and($first)->toHaveCount(3)
        ->and($first[0])->toStartWith('session:')
        ->and($first[1])->toStartWith('upload:')
        ->and($first[2])->toStartWith('check:')
        // Another title is another upload: it must not pick up the old session.
        ->and($keys(($this->video)(['title' => 'Another title'])))->not->toBe($first)
        ->and(array_map(fn ($step) => $step->repeatable, $this->youtube->plan(($this->video)())->steps))->toBe([true, true, true]);

    $withThumbnail = $keys(($this->video)(extraMedia: [$this->file('image/jpeg', 'JPEG', id: 'med_2')]));

    expect($withThumbnail)->toHaveCount(4)->and($withThumbnail[2])->toStartWith('thumbnail:');
});

/*
| Uploading
*/
it('uploads a video in chunks over a resumable session, sets the thumbnail and reports the watch address', function () {
    fakeYouTube($this->server);

    $request = ($this->video)(
        ['tags' => ['launch', 'behind the scenes'], 'category_id' => '28', 'notify_subscribers' => false, 'embeddable' => false, 'license' => 'creativeCommon', 'contains_synthetic_media' => true, 'privacy' => 'unlisted', 'made_for_kids' => true],
        extraMedia: [$this->file('image/jpeg', 'JPEG-THUMBNAIL', id: 'med_2')],
    );

    $result = $this->runPlan($this->youtube, $request, $this->contextFor(($this->channel)()));

    expect($result->status)->toBe(StepResult::PUBLISHED)
        ->and($result->externalId)->toBe('VID-9xQ')
        ->and($result->url)->toBe('https://www.youtube.com/watch?v=VID-9xQ')
        ->and($result->data['thumbnail'])->toBe(['set' => true])
        // The file arrived whole, byte for byte.
        ->and($this->server['bytes'])->toBe($this->bytes)
        ->and($this->server['sessions'])->toBe(1)
        ->and($this->server['videos'])->toBe(1);

    $session = $this->requestsTo('uploadType=resumable&part=', 'POST')->sole();

    expect($session->url())->toContain('part=snippet%2Cstatus')->toContain('notifySubscribers=false')
        ->and($session->header('Authorization')[0])->toBe('Bearer yt-access')
        ->and($session->header('X-Upload-Content-Length')[0])->toBe((string) strlen($this->bytes))
        ->and($session->header('X-Upload-Content-Type')[0])->toBe('video/mp4')
        ->and($session->header('Content-Type')[0])->toBe('application/json; charset=UTF-8')
        ->and(json_decode($session->body(), true))->toBe([
            'snippet' => ['title' => 'Launch day', 'description' => 'What we built this year.', 'tags' => ['launch', 'behind the scenes'], 'categoryId' => '28'],
            'status' => ['privacyStatus' => 'unlisted', 'selfDeclaredMadeForKids' => true, 'embeddable' => false, 'license' => 'creativeCommon', 'containsSyntheticMedia' => true],
        ]);

    $puts = $this->requestsTo('upload_id=SESSION-1', 'PUT');
    $total = strlen($this->bytes);

    // First "how far are you?", then every chunk in order: multiples of 256 KiB, the rest last.
    expect($puts->map(fn (Request $put) => $put->header('Content-Range')[0])->all())->toBe([
        "bytes */{$total}",
        'bytes 0-'.(YT_CHUNK - 1)."/{$total}",
        'bytes '.YT_CHUNK.'-'.(2 * YT_CHUNK - 1)."/{$total}",
        'bytes '.(2 * YT_CHUNK).'-'.($total - 1)."/{$total}",
    ])->and($puts[1]->header('Content-Type')[0])->toBe('video/mp4');

    $thumbnail = $this->requestsTo('/thumbnails/set')->sole();

    expect($thumbnail->url())->toContain('videoId=VID-9xQ')
        ->and($thumbnail->body())->toBe('JPEG-THUMBNAIL')
        ->and($thumbnail->header('Content-Type')[0])->toBe('image/jpeg');
});

it('sends defaults when nothing else was chosen, and gives a Short its own address', function () {
    fakeYouTube($this->server);

    $result = $this->runPlan($this->youtube, ($this->video)(type: 'short', width: 1080, height: 1920, durationMs: 42_000, text: ''), $this->contextFor(($this->channel)()));

    $session = $this->requestsTo('uploadType=resumable&part=', 'POST')->sole();

    expect($result->url)->toBe('https://www.youtube.com/shorts/VID-9xQ')
        ->and($session->url())->toContain('notifySubscribers=true')
        ->and(json_decode($session->body(), true))->toBe([
            'snippet' => ['title' => 'Launch day', 'categoryId' => '22'],
            'status' => ['privacyStatus' => 'public', 'selfDeclaredMadeForKids' => false],
        ]);
});

it('lets go of the worker after its time window and goes on from where YouTube says it is', function () {
    fakeYouTube($this->server);
    // No time at all: every run sends exactly one chunk.
    config(['publishing.upload.slice_seconds' => 0]);

    $request = ($this->video)();
    $ctx = $this->contextFor(($this->channel)());
    $steps = $this->youtube->plan($request)->steps;

    $done = new Checkpoint;
    $done = $done->with($steps[0]->key, $this->youtube->run($steps[0], $request, $ctx, $done)->data);

    $first = $this->youtube->run($steps[1], $request, $ctx, $done);

    expect($first->status)->toBe(StepResult::WAIT)
        ->and(strlen($this->server['bytes']))->toBe(YT_CHUNK);

    $second = $this->youtube->run($steps[1], $request, $ctx, $done);

    expect($second->status)->toBe(StepResult::WAIT)
        ->and(strlen($this->server['bytes']))->toBe(2 * YT_CHUNK);

    $third = $this->youtube->run($steps[1], $request, $ctx, $done);

    expect($third->status)->toBe(StepResult::DONE)
        ->and($third->data)->toBe(['video_id' => 'VID-9xQ'])
        ->and($this->server['bytes'])->toBe($this->bytes)
        // One session for the whole upload, and one video.
        ->and($this->server['sessions'])->toBe(1)
        ->and($this->server['videos'])->toBe(1);
});

it('resumes after a crash from the session in the checkpoint, without opening a new one', function () {
    // A first worker got one chunk across and died before it could write anything down.
    $this->server['bytes'] = substr($this->bytes, 0, YT_CHUNK);
    fakeYouTube($this->server);

    $request = ($this->video)();
    $steps = $this->youtube->plan($request)->steps;
    $done = (new Checkpoint)->with($steps[0]->key, ['uri' => YT_SESSION, 'size' => strlen($this->bytes)]);

    $result = $this->runPlan($this->youtube, $request, $this->contextFor(($this->channel)()), $done);
    $total = strlen($this->bytes);

    expect($result->externalId)->toBe('VID-9xQ')
        ->and($this->server['bytes'])->toBe($this->bytes)
        ->and($this->server['sessions'])->toBe(0)
        ->and($this->requestsTo('upload_id=SESSION-1', 'PUT')->map(fn (Request $put) => $put->header('Content-Range')[0])->all())->toBe([
            "bytes */{$total}",
            'bytes '.YT_CHUNK.'-'.(2 * YT_CHUNK - 1)."/{$total}",
            'bytes '.(2 * YT_CHUNK).'-'.($total - 1)."/{$total}",
        ]);
});

it('does not upload again when the last chunk arrived but the answer was lost', function () {
    // YouTube has every byte and made the video; we never heard.
    $this->server['bytes'] = $this->bytes;
    $this->server['finished'] = true;
    $this->server['videos'] = 1;
    fakeYouTube($this->server);

    $request = ($this->video)();
    $steps = $this->youtube->plan($request)->steps;
    $done = (new Checkpoint)->with($steps[0]->key, ['uri' => YT_SESSION, 'size' => strlen($this->bytes)]);

    $result = $this->runPlan($this->youtube, $request, $this->contextFor(($this->channel)()), $done);

    expect($result->externalId)->toBe('VID-9xQ')
        ->and($this->server['videos'])->toBe(1)
        // Only the question; not one byte was sent a second time.
        ->and($this->requestsTo('upload_id=SESSION-1', 'PUT'))->toHaveCount(1);
});

it('goes on from the bytes YouTube really kept when it kept fewer than were sent', function () {
    $dropped = false;

    fakeYouTube($this->server, ['chunk' => function (Request $request, ArrayObject $server) use (&$dropped) {
        if ($dropped || strlen($server['bytes']) !== YT_CHUNK) {
            return null;
        }

        // Keep only half of the second chunk.
        $dropped = true;
        $server['bytes'] .= substr($request->body(), 0, YT_CHUNK / 2);

        return Http::response('', 308, ['Range' => 'bytes=0-'.(strlen($server['bytes']) - 1)]);
    }]);

    $this->runPlan($this->youtube, ($this->video)(), $this->contextFor(($this->channel)()));

    expect($this->server['bytes'])->toBe($this->bytes)
        ->and($this->requestsTo('upload_id=SESSION-1', 'PUT')[3]->header('Content-Range')[0])->toStartWith('bytes '.(YT_CHUNK + YT_CHUNK / 2).'-');
});

/*
| Failures
*/
it('reports a used-up quota as a typed error that waits for the reset', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-25 20:00:00', 'America/Los_Angeles'));
    fakeYouTube($this->server, ['session' => Http::response(ytError('quotaExceeded', 403, 'The request cannot be completed because you have exceeded your quota.'), 403)]);

    try {
        $this->runPlan($this->youtube, ($this->video)(), $this->contextFor(($this->channel)()));
        $this->fail('No error.');
    } catch (QuotaExceeded $e) {
        expect($e->kind)->toBe(ErrorKind::RateLimited)
            ->and($e->reason)->toBe('quota_exceeded')
            ->and($e->httpStatus)->toBe(403)
            // Four hours to midnight in California, plus a minute.
            ->and($e->retryAfter)->toBe(4 * 3600 + 60)
            ->and($e->getMessage())->toContain('allowance');
    }

    expect($this->server['bytes'])->toBe('');
});

it('classifies what YouTube answers', function (array $body, int $status, string $class, ?string $reason) {
    fakeYouTube($this->server, ['session' => Http::response($body, $status, ['Retry-After' => '120'])]);

    try {
        $this->runPlan($this->youtube, ($this->video)(), $this->contextFor(($this->channel)()));
    } catch (ConnectorException $e) {
        expect($e)->toBeInstanceOf($class)->and($e->reason)->toBe($reason);

        return;
    }

    $this->fail('No error.');
})->with([
    'expired token' => [ytError('authError', 401), 401, AuthExpired::class, 'token_revoked'],
    'missing scope' => [ytError('insufficientPermissions'), 403, AuthExpired::class, 'permission_missing'],
    'channel gone' => [ytError('youtubeSignupRequired', 401), 401, AuthExpired::class, 'account_mismatch'],
    'rate limit' => [ytError('rateLimitExceeded'), 403, RateLimited::class, 'rate_limited'],
    'too many requests' => [[], 429, RateLimited::class, 'rate_limited'],
    'daily upload limit of the channel' => [ytError('uploadLimitExceeded', 400), 400, PermanentError::class, 'upload_limit'],
    'title refused' => [ytError('invalidTitle', 400), 400, InvalidInput::class, 'option_invalid'],
    'category refused' => [ytError('invalidCategoryId', 400), 400, InvalidInput::class, 'option_invalid'],
    'privacy refused' => [ytError('forbiddenPrivacySetting'), 403, InvalidInput::class, 'option_invalid'],
    'plain refusal' => [ytError('forbidden'), 403, PermanentError::class, 'platform_rejected'],
    'server error' => [ytError('backendError', 503), 503, TransientError::class, 'platform_unavailable'],
]);

it('treats a failed chunk as temporary and a dead session as lost', function () {
    fakeYouTube($this->server, ['chunk' => fn () => Http::response('', 503)]);

    $request = ($this->video)();
    $ctx = $this->contextFor(($this->channel)());

    expect(fn () => $this->runPlan($this->youtube, $request, $ctx))->toThrow(TransientError::class);

    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake([
        YT_UPLOAD.'/videos?uploadType=resumable&part=*' => Http::response('', 200, ['Location' => YT_SESSION]),
        YT_SESSION => Http::response(['error' => ['message' => 'Not Found']], 404),
    ]);

    try {
        $this->runPlan($this->youtube, $request, $ctx);
        $this->fail('No error.');
    } catch (PermanentError $e) {
        // The engine is told to open a new session and upload again.
        expect($e)->toBeInstanceOf(RestartPlan::class)
            ->and($e->fromStep)->toStartWith('session:')
            ->and($e->reason)->toBe('upload_session_lost')->and($e->getMessage())->toContain('Nothing was posted');
    }
});

it('keeps the video when YouTube refuses only the thumbnail', function () {
    fakeYouTube($this->server, ['thumbnail' => Http::response(ytError('forbidden', 403, "The authenticated user doesn't have permissions to upload and set custom video thumbnails."), 403)]);

    $result = $this->runPlan($this->youtube, ($this->video)(extraMedia: [$this->file('image/png', 'PNG', id: 'med_2')]), $this->contextFor(($this->channel)()));

    expect($result->status)->toBe(StepResult::PUBLISHED)
        ->and($result->data['thumbnail']['set'])->toBeFalse()
        ->and($result->data['thumbnail']['reason'])->toContain('custom video thumbnails');
});

it('retries the thumbnail when the refusal is temporary', function () {
    fakeYouTube($this->server, ['thumbnail' => Http::response(ytError('uploadRateLimitExceeded', 429), 429)]);

    $this->runPlan($this->youtube, ($this->video)(extraMedia: [$this->file('image/png', 'PNG', id: 'med_2')]), $this->contextFor(($this->channel)()));
})->throws(RateLimited::class);

it('fails the post when YouTube rejects the video right after the upload', function (array $status, string $reason, string $message) {
    fakeYouTube($this->server, ['status' => Http::response(['items' => [['id' => 'VID-9xQ', 'status' => $status]]])]);

    try {
        $this->runPlan($this->youtube, ($this->video)(), $this->contextFor(($this->channel)()));
        $this->fail('No error.');
    } catch (PermanentError $e) {
        expect($e->reason)->toBe($reason)->and($e->getMessage())->toContain($message);
    }
})->with([
    'duplicate' => [['uploadStatus' => 'rejected', 'rejectionReason' => 'duplicate'], 'platform_rejected', 'already has this exact video'],
    'too long for the channel' => [['uploadStatus' => 'rejected', 'rejectionReason' => 'length'], 'platform_rejected', 'youtube.com/verify'],
    'unreadable file' => [['uploadStatus' => 'failed', 'failureReason' => 'codec'], 'media_rejected', 'codec'],
    'deleted' => [['uploadStatus' => 'deleted'], 'platform_rejected', 'removed'],
]);

it('waits while a new video is not listed yet, and says which privacy YouTube really gave it', function () {
    fakeYouTube($this->server, ['status' => Http::sequence()
        ->push(['items' => []])
        // An unaudited API project: asked for public, got private.
        ->push(['items' => [['id' => 'VID-9xQ', 'status' => ['uploadStatus' => 'processed', 'privacyStatus' => 'private']]]])]);

    $result = $this->runPlan($this->youtube, ($this->video)(), $this->contextFor(($this->channel)()));

    expect($this->waits)->toBe(1)
        ->and($result->data)->toMatchArray(['upload_status' => 'processed', 'privacy' => 'private', 'privacy_asked' => 'public']);
});

/*
| Deleting and resources
*/
it('deletes a video only when the connection may', function () {
    Http::fake([YT_API.'/videos*' => Http::response('', 204)]);

    expect(fn () => $this->youtube->delete('VID-9xQ', $this->contextFor(($this->channel)())))
        ->toThrow(PermanentError::class, 'may upload videos but not delete them');

    Http::assertNothingSent();

    $this->youtube->delete('VID-9xQ', $this->contextFor(($this->channel)([
        'external_id' => 'UC-two',
        'scopes' => ['https://www.googleapis.com/auth/youtube.upload', 'https://www.googleapis.com/auth/youtube.force-ssl'],
    ])));

    $delete = $this->requestsTo('/videos', 'DELETE')->sole();

    expect($delete->url())->toBe(YT_API.'/videos?id=VID-9xQ');
});

it('lists the categories a video can be put in', function () {
    Http::fake([YT_API.'/videoCategories*' => Http::response(['items' => [
        ['id' => '1', 'snippet' => ['title' => 'Film & Animation', 'assignable' => true]],
        ['id' => '18', 'snippet' => ['title' => 'Short Movies', 'assignable' => false]],
        ['id' => '28', 'snippet' => ['title' => 'Science & Technology', 'assignable' => true]],
    ]])]);

    $ctx = $this->contextFor(($this->channel)());

    expect($this->youtube->resources('categories', $ctx, ['region' => 'my']))->toBe([
        ['id' => '1', 'name' => 'Film & Animation'],
        ['id' => '28', 'name' => 'Science & Technology'],
    ])->and($this->requestsTo('/videoCategories')->sole()['regionCode'])->toBe('MY')
        ->and($this->youtube->resources('playlists', $ctx))->toBe([]);
});

/*
| Through the engine
*/
it('publishes through the engine: validated from the probe facts, uploaded once, resumed after a lost worker', function () {
    $this->fakeMedia();
    config(['publishing.jitter' => 0]);
    $channel = ($this->channel)();
    fakeYouTube($this->server);

    $video = $this->media->add($this->team, 'video/mp4', strlen($this->bytes), $this->bytes, width: 1920, height: 1080, durationMs: 200_000, probe: ['video_codec' => 'h264']);
    $target = fn (string $type, array $options = YT_OPTIONS) => ['targets' => [['channel_id' => $channel->id, 'post_type' => $type, 'options' => $options]], 'media' => [['media_id' => $video]]];

    // A landscape, 200 second video is not a Short: refused when scheduling, from what the library measured.
    expect(fn () => $this->scheduled($this->user, $this->team, [$channel], text: 'Description', extra: $target('short')))
        ->toThrow(PostValidationFailed::class);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Description', extra: $target('video'));
    $this->makeDue($post);

    // One chunk per run, as if every run were cut short.
    config(['publishing.upload.slice_seconds' => 0]);
    $this->tick();

    $row = $this->target($post);

    expect($row->status)->toBe(PostTargetStatus::Processing)
        ->and(strlen($this->server['bytes']))->toBe(YT_CHUNK);

    for ($run = 0; $run < 5 && $this->target($post)->status !== PostTargetStatus::Published; $run++) {
        $this->travel(3)->seconds();
        $this->tick();
    }

    $row = $this->target($post);

    expect($row->status)->toBe(PostTargetStatus::Published)
        ->and($row->external_id)->toBe('VID-9xQ')
        ->and($row->external_url)->toBe('https://www.youtube.com/watch?v=VID-9xQ')
        ->and($this->server['bytes'])->toBe($this->bytes)
        ->and($this->server['sessions'])->toBe(1)
        ->and($this->server['videos'])->toBe(1)
        ->and(PublishStep::query()->where('post_target_id', $row->id)->where('status', PublishStep::SUCCEEDED)->count())->toBe(3);
});

it('keeps the channel connected and tries again later when the quota is used up', function () {
    $this->fakeMedia();
    $channel = ($this->channel)();
    fakeYouTube($this->server, ['session' => Http::response(ytError('quotaExceeded'), 403)]);

    $video = $this->media->add($this->team, 'video/mp4', strlen($this->bytes), $this->bytes);
    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Description', extra: [
        'targets' => [['channel_id' => $channel->id, 'post_type' => 'video', 'options' => YT_OPTIONS]],
        'media' => [['media_id' => $video]],
    ]);
    $this->makeDue($post);
    $this->tick();

    $row = $this->target($post);

    expect($row->status)->toBe(PostTargetStatus::Retrying)
        ->and($row->error_code)->toBe('platform_rate_limited')
        ->and($row->due_at->isFuture())->toBeTrue()
        ->and($channel->fresh()->status)->toBe(ChannelStatus::Active);
});
