<?php

use App\Connectors\Bluesky\BlueskyConnector;
use App\Connectors\Mastodon\MastodonConnector;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepResult;
use App\Enums\ChannelStatus;
use App\Enums\HoldReason;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Models\PublishStep;
use App\Support\SafeHttp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Posts\Support\BuildsPosts;
use Tests\Feature\Posts\Support\RealChannels;

uses(BuildsPosts::class, RealChannels::class);

/*
| The real Bluesky and Mastodon connectors, driven by the engine, against
| `Http::fake`. No request ever leaves the test.
*/
beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->fakeMedia();
    Http::preventStrayRequests();
    config(['publishing.jitter' => 0]);

    $this->sent = fn (string $path) => Http::recorded(fn (Request $request) => str_contains($request->url(), $path))->map(fn ($pair) => $pair[0])->values();
});

afterEach(fn () => SafeHttp::resolveUsing(null));

const BSKY = 'https://morel.us-east.host.bsky.network/xrpc/';
const MASTO = 'https://mastodon.example.org';

function bskyBlob(string $cid): array
{
    return ['blob' => ['$type' => 'blob', 'ref' => ['$link' => $cid], 'mimeType' => 'image/jpeg', 'size' => 11]];
}

/*
| Bluesky
*/
it('publishes images to Bluesky: one uploadBlob per image, then a post that embeds them with alt text', function () {
    $channel = $this->blueskyChannel($this->team);
    $first = $this->media->add($this->team, 'image/jpeg', 11, 'JPEG-BYTES-1', width: 1600, height: 900);
    $second = $this->media->add($this->team, 'image/png', 11, 'PNG-BYTES-22', alt: 'From the library', width: null, height: null);

    Http::fake([
        BSKY.'com.atproto.repo.uploadBlob' => Http::sequence()->push(bskyBlob('bafk-one'))->push(bskyBlob('bafk-two')),
        BSKY.'com.atproto.repo.createRecord' => Http::response(['uri' => 'at://'.self::BSKY_DID.'/app.bsky.feed.post/3lbimg', 'cid' => 'bafy-post']),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Two pictures', extra: [
        'media' => [['media_id' => $first, 'alt_text' => 'A sunset over the sea'], ['media_id' => $second]],
    ]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->external_id)->toBe('at://'.self::BSKY_DID.'/app.bsky.feed.post/3lbimg')
        ->and($target->external_url)->toBe('https://bsky.app/profile/ada.bsky.social/post/3lbimg')
        ->and(PublishStep::query()->where('post_target_id', $target->id)->orderBy('seq')->pluck('step_key')->all())
        ->toBe(['media:0:upload', 'media:1:upload', 'create_record']);

    $uploads = ($this->sent)('uploadBlob');

    expect($uploads)->toHaveCount(2)
        // The raw bytes, with the file's own type.
        ->and($uploads[0]->body())->toBe('JPEG-BYTES-1')
        ->and($uploads[0]->header('Content-Type')[0])->toBe('image/jpeg')
        ->and($uploads[1]->body())->toBe('PNG-BYTES-22')
        ->and($uploads[1]->header('Content-Type')[0])->toBe('image/png')
        ->and($uploads[0]->hasHeader('Authorization'))->toBeTrue();

    $record = ($this->sent)('createRecord')->sole()['record'];

    expect($record['text'])->toBe('Two pictures')
        ->and($record['embed']['$type'])->toBe('app.bsky.embed.images')
        ->and($record['embed']['images'])->toHaveCount(2)
        ->and($record['embed']['images'][0])->toBe([
            'alt' => 'A sunset over the sea',
            'image' => bskyBlob('bafk-one')['blob'],
            'aspectRatio' => ['width' => 1600, 'height' => 900],
        ])
        // The library's alt text is used when the post gives none; no aspect ratio without dimensions.
        ->and($record['embed']['images'][1])->toBe(['alt' => 'From the library', 'image' => bskyBlob('bafk-two')['blob']])
        ->and($record)->not->toHaveKey('reply');
});

it('does not upload an image again when the Bluesky post has to be retried', function () {
    $channel = $this->blueskyChannel($this->team);
    $image = $this->media->add($this->team, 'image/jpeg', 11, 'JPEG-BYTES-1');

    Http::fake([
        BSKY.'com.atproto.repo.uploadBlob' => Http::response(bskyBlob('bafk-one')),
        BSKY.'com.atproto.repo.createRecord' => Http::sequence()
            ->push(['error' => 'UpstreamFailure', 'message' => 'try later'], 502)
            ->push(['uri' => 'at://'.self::BSKY_DID.'/app.bsky.feed.post/3lbretry', 'cid' => 'bafy-post']),
        // Nothing with this text was written: it is safe to create it.
        BSKY.'com.atproto.repo.listRecords*' => Http::response(['records' => [
            ['uri' => 'at://'.self::BSKY_DID.'/app.bsky.feed.post/3lbold', 'cid' => 'c', 'value' => ['text' => 'Something older', 'createdAt' => now()->toIso8601String()]],
        ]]),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'One picture', extra: ['media' => [['media_id' => $image]]]);
    $this->makeDue($post);

    $this->tick();
    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying);

    $this->travel(61)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and(($this->sent)('uploadBlob'))->toHaveCount(1)
        ->and(($this->sent)('listRecords'))->toHaveCount(1)
        ->and(($this->sent)('createRecord'))->toHaveCount(2);
});

it('finds a Bluesky post that went out before a crash instead of posting it twice', function () {
    $channel = $this->blueskyChannel($this->team);
    $connector = app(BlueskyConnector::class);
    $request = new PublishRequest('pt_1', 'Did this go out?');
    $step = $connector->plan($request)->steps[0];
    $context = app(ChannelContexts::class)->for($channel);

    Http::fake([BSKY.'com.atproto.repo.listRecords*' => Http::response(['records' => [
        ['uri' => 'at://'.self::BSKY_DID.'/app.bsky.feed.post/3lbsame', 'cid' => 'c1', 'value' => ['text' => 'Did this go out?', 'createdAt' => now()->subDay()->toIso8601String()]],
        ['uri' => 'at://'.self::BSKY_DID.'/app.bsky.feed.post/3lbreply', 'cid' => 'c2', 'value' => ['text' => 'Did this go out?', 'createdAt' => now()->toIso8601String(), 'reply' => ['parent' => ['uri' => 'at://x/y/z']]]],
        ['uri' => 'at://'.self::BSKY_DID.'/app.bsky.feed.post/3lbfound', 'cid' => 'c3', 'value' => ['text' => 'Did this go out?', 'createdAt' => now()->toIso8601String()]],
    ]])]);

    $asked = new Step($step->key, false, [...$step->payload, 'started_at' => now()->subSeconds(30)->toIso8601String()]);
    $found = $connector->reconcile($asked, $request, $context, new Checkpoint);

    // Not the day-old post with the same text, not the reply: the one written since the step started.
    expect($found->status)->toBe(StepResult::PUBLISHED)
        ->and($found->externalId)->toBe('at://'.self::BSKY_DID.'/app.bsky.feed.post/3lbfound');

    $other = $connector->reconcile($asked, new PublishRequest('pt_1', 'Never posted'), $context, new Checkpoint);

    expect($other->status)->toBe(StepResult::ABSENT)
        // Without knowing when the step started, it cannot tell.
        ->and($connector->reconcile($step, $request, $context, new Checkpoint))->toBeNull();
});

it('publishes a Bluesky thread: each part replies to the one before and names the first as root', function () {
    $channel = $this->blueskyChannel($this->team);
    $image = $this->media->add($this->team, 'image/webp', 9, 'WEBP-DATA');
    $uri = fn (string $key) => 'at://'.self::BSKY_DID.'/app.bsky.feed.post/'.$key;

    Http::fake([
        BSKY.'com.atproto.repo.uploadBlob' => Http::response(bskyBlob('bafk-part')),
        BSKY.'com.atproto.repo.createRecord' => Http::sequence()
            ->push(['uri' => $uri('3lbone'), 'cid' => 'cid-one'])
            ->push(['uri' => $uri('3lbtwo'), 'cid' => 'cid-two'])
            ->push(['uri' => $uri('3lbthree'), 'cid' => 'cid-three']),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'One', extra: [
        'chain' => [['text' => 'Two', 'media' => [['media_id' => $image, 'alt_text' => 'Chart']]], ['text' => 'Three https://zenister.ai']],
    ]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);
    $records = ($this->sent)('createRecord')->map(fn (Request $request) => $request['record']);

    expect($target->status)->toBe(PostTargetStatus::Published)
        // The target is the first post of the thread.
        ->and($target->external_id)->toBe($uri('3lbone'))
        ->and($target->external_url)->toBe('https://bsky.app/profile/ada.bsky.social/post/3lbone')
        ->and(PublishStep::query()->where('post_target_id', $target->id)->orderBy('seq')->pluck('step_key')->all())
        ->toBe(['create_record', 'thread:1:media:0:upload', 'thread:1', 'thread:2'])
        ->and($records->pluck('text')->all())->toBe(['One', 'Two', 'Three https://zenister.ai'])
        ->and($records[0])->not->toHaveKey('reply')
        ->and($records[1]['reply'])->toBe([
            'root' => ['uri' => $uri('3lbone'), 'cid' => 'cid-one'],
            'parent' => ['uri' => $uri('3lbone'), 'cid' => 'cid-one'],
        ])
        ->and($records[1]['embed']['images'][0]['alt'])->toBe('Chart')
        ->and($records[2]['reply'])->toBe([
            'root' => ['uri' => $uri('3lbone'), 'cid' => 'cid-one'],
            'parent' => ['uri' => $uri('3lbtwo'), 'cid' => 'cid-two'],
        ])
        ->and($records[2]['facets'][0]['features'][0]['uri'])->toBe('https://zenister.ai');
});

it('resumes a Bluesky thread in the middle after the platform refused a part', function () {
    $channel = $this->blueskyChannel($this->team);
    $uri = fn (string $key) => 'at://'.self::BSKY_DID.'/app.bsky.feed.post/'.$key;

    Http::fake([BSKY.'com.atproto.repo.createRecord' => Http::sequence()
        ->push(['uri' => $uri('3lbone'), 'cid' => 'cid-one'])
        ->push(['error' => 'RateLimitExceeded', 'message' => 'Rate Limit Exceeded'], 429, ['Retry-After' => '30'])
        ->push(['uri' => $uri('3lbtwo'), 'cid' => 'cid-two'])
        ->push(['uri' => $uri('3lbthree'), 'cid' => 'cid-three'])]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'One', extra: ['chain' => [['text' => 'Two'], ['text' => 'Three']]]);
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying)
        ->and((int) round(now()->diffInSeconds($this->target($post)->due_at)))->toBe(30);

    $this->travel(31)->seconds();
    $this->tick();

    $texts = ($this->sent)('createRecord')->map(fn (Request $request) => $request['record']['text'])->all();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        // "One" was sent once; the thread carried on from "Two".
        ->and($texts)->toBe(['One', 'Two', 'Two', 'Three'])
        ->and(($this->sent)('createRecord')[3]['record']['reply']['parent']['uri'])->toBe($uri('3lbtwo'));
});

it('holds a Bluesky post when the session is gone for good', function () {
    $channel = $this->blueskyChannel($this->team);

    Http::fake([
        BSKY.'com.atproto.repo.createRecord' => Http::response(['error' => 'ExpiredToken', 'message' => 'Token has expired'], 400),
        BSKY.'com.atproto.server.refreshSession' => Http::response(['error' => 'ExpiredToken', 'message' => 'Token has been revoked'], 400),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($post);
    $this->tick();

    expect($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($this->target($post)->status)->toBe(PostTargetStatus::Scheduled)
        ->and($this->target($post)->hold_reason)->toBe(HoldReason::ChannelReconnectRequired)
        ->and($post->fresh()->status)->toBe(PostStatus::Scheduled);
});

/*
| Mastodon
*/
it('publishes images to Mastodon: uploads with a description, waits for processing, then posts with the media ids', function () {
    $channel = $this->mastodonChannel($this->team);
    $ready = $this->media->add($this->team, 'image/png', 9, 'PNG-BYTES');
    $slow = $this->media->add($this->team, 'image/gif', 9, 'GIF-BYTES');

    Http::fake([
        MASTO.'/api/v2/media' => Http::sequence()
            ->push(['id' => '901', 'type' => 'image', 'url' => 'https://files.mastodon.example.org/901.png'], 200)
            // 202: accepted, still processing.
            ->push(['id' => '902', 'type' => 'gifv', 'url' => null], 202),
        MASTO.'/api/v1/media/902' => Http::sequence()
            ->push(['id' => '902', 'url' => null], 206)
            ->push(['id' => '902', 'url' => 'https://files.mastodon.example.org/902.mp4'], 200),
        MASTO.'/api/v1/statuses' => Http::response(['id' => '11500', 'url' => 'https://mastodon.example.org/@ada/11500']),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'With media', extra: [
        'media' => [['media_id' => $ready, 'alt_text' => 'A diagram of the engine'], ['media_id' => $slow]],
    ]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);

    // The second file is still processing: no status yet, and no worker is held.
    expect($target->status)->toBe(PostTargetStatus::Processing)
        ->and((int) round(now()->diffInSeconds($target->due_at)))->toBe(3)
        ->and(($this->sent)('/api/v1/statuses'))->toHaveCount(0);

    $this->travel(4)->seconds();
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->external_id)->toBe('11500')
        ->and($target->external_url)->toBe('https://mastodon.example.org/@ada/11500');

    $uploads = ($this->sent)('/api/v2/media');
    $part = fn (Request $request, string $name) => collect($request->data())->firstWhere('name', $name);

    // Each file was uploaded once, although the target was run twice.
    expect($uploads)->toHaveCount(2)
        ->and($uploads[0]->isMultipart())->toBeTrue()
        ->and($part($uploads[0], 'file')['contents'])->toBe('PNG-BYTES')
        ->and($part($uploads[0], 'file')['filename'])->toBe('upload.png')
        ->and($part($uploads[0], 'description')['contents'])->toBe('A diagram of the engine')
        ->and($part($uploads[1], 'file')['filename'])->toBe('upload.gif')
        ->and($part($uploads[1], 'description'))->toBeNull()
        ->and(($this->sent)('/api/v1/media/902'))->toHaveCount(2);

    $status = ($this->sent)('/api/v1/statuses')->sole();

    expect($status['status'])->toBe('With media')
        ->and($status['media_ids'])->toBe(['901', '902'])
        ->and($status->hasHeader('Idempotency-Key'))->toBeTrue()
        ->and($status->data())->not->toHaveKey('in_reply_to_id');
});

it('publishes a Mastodon thread with a stable idempotency key per part', function () {
    $channel = $this->mastodonChannel($this->team);

    Http::fake([MASTO.'/api/v1/statuses' => Http::sequence()
        ->push(['id' => '201', 'url' => MASTO.'/@ada/201'])
        ->push(['id' => '202', 'url' => MASTO.'/@ada/202'])
        ->push(['error' => 'Service Unavailable'], 503)
        ->push(['id' => '203', 'url' => MASTO.'/@ada/203'])]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'One', extra: [
        'chain' => [['text' => 'Two'], ['text' => 'Three']],
        'targets' => [['channel_id' => $channel->id, 'options' => ['visibility' => 'unlisted']]],
    ]);
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying);

    $this->travel(61)->seconds();
    $this->tick();

    $target = $this->target($post);
    $sent = ($this->sent)('/api/v1/statuses');
    $keys = $sent->map(fn (Request $request) => $request->header('Idempotency-Key')[0])->all();

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->external_id)->toBe('201')
        ->and($target->external_url)->toBe(MASTO.'/@ada/201')
        ->and($sent->map(fn (Request $request) => $request['status'])->all())->toBe(['One', 'Two', 'Three', 'Three'])
        ->and($sent[0]->data())->not->toHaveKey('in_reply_to_id')
        ->and($sent[1]['in_reply_to_id'])->toBe('201')
        ->and($sent[2]['in_reply_to_id'])->toBe('202')
        ->and($sent[3]['in_reply_to_id'])->toBe('202')
        ->and($sent[1]['visibility'])->toBe('unlisted')
        // A different key per part, the same key when a part is sent again.
        ->and(array_unique($keys))->toHaveCount(3)
        ->and($keys[2])->toBe($keys[3]);
});

/*
| Telegram and WordPress with media
*/
it('publishes a Telegram album whose text is too long for a caption: the album, then the text, as one post', function () {
    $channel = $this->telegramChannel($this->team);
    $api = 'https://api.telegram.org/bot123456:AAF-test-token-0123456789abcdefghij';
    $text = str_repeat('A long story. ', 90); // 1,260 characters

    Http::fake([
        $api.'/sendMediaGroup' => Http::response(['ok' => true, 'result' => [['message_id' => 70], ['message_id' => 71]]]),
        $api.'/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 72]]),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: $text, extra: ['media' => [
        ['media_id' => $this->media->add($this->team, 'image/jpeg', 2048)],
        ['media_id' => $this->media->add($this->team, 'image/png', 4096)],
    ]]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Published)
        // Every message of the post, so deleting it removes them all.
        ->and($target->external_id)->toBe('-1001234567890:70,71,72')
        ->and(PublishStep::query()->where('post_target_id', $target->id)->orderBy('seq')->pluck('repeatable', 'step_key')->all())->toBe(['send_media' => false, 'send_text' => false])
        ->and(($this->sent)('/sendMediaGroup'))->toHaveCount(1)
        ->and(array_column(($this->sent)('/sendMediaGroup')[0]['media'], 'type'))->toBe(['photo', 'photo'])
        ->and(($this->sent)('/sendMediaGroup')[0]['media'][0])->not->toHaveKey('caption')
        ->and(($this->sent)('/sendMessage')->sole()['text'])->toBe($text);
});

it('publishes a WordPress article with its images through the engine', function () {
    $channel = $this->wordpressChannel($this->team);
    $root = 'https://blog.example.org/wp-json/wp/v2';

    Http::fake([
        $root.'/media?*' => Http::response([]),
        $root.'/media' => Http::sequence()
            ->push(['id' => 501, 'source_url' => 'https://blog.example.org/wp-content/uploads/one.jpg'], 201)
            ->push(['id' => 502, 'source_url' => 'https://blog.example.org/wp-content/uploads/two.jpg'], 201),
        $root.'/posts' => Http::response(['id' => 88, 'link' => 'https://blog.example.org/hello/'], 201),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Hello from Zenister', extra: ['media' => [
        ['media_id' => $this->media->add($this->team, 'image/jpeg', 2048, alt: 'A loaf')],
        ['media_id' => $this->media->add($this->team, 'image/jpeg', 2048, alt: 'A crumb shot')],
    ]]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);
    $created = ($this->sent)('/wp/v2/posts')->sole();

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->external_id)->toBe('88')
        ->and($target->external_url)->toBe('https://blog.example.org/hello/')
        ->and(PublishStep::query()->where('post_target_id', $target->id)->orderBy('seq')->pluck('repeatable')->all())->toBe([true, true, false])
        ->and($created['featured_media'])->toBe(501)
        ->and($created['content'])->toContain('wp-image-502')->toContain('alt="A crumb shot"')->not->toContain('wp-image-501');
});

it('keeps the plan of each connector stable between calls', function (string $platform) {
    $connector = $platform === 'bluesky' ? app(BlueskyConnector::class) : app(MastodonConnector::class);
    $media = new PublishMedia('m1', 'https://media.test/m1', 'image/jpeg', 2048);
    $request = new PublishRequest('pt_1', 'One', [$media], ['chain' => [['text' => 'Two', 'media' => [$media]], ['text' => 'Three', 'media' => []]]]);

    $keys = fn () => array_map(fn (Step $step) => $step->key, $connector->plan($request)->steps);

    expect($keys())->toBe($keys())->and(array_unique($keys()))->toHaveCount(count($keys()));
})->with(['bluesky', 'mastodon']);
