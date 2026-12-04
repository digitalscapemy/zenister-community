<?php

use App\Actions\Channels\DisconnectChannel;
use App\Actions\Posts\RetryTarget;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Manifest\WeightedText;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Connectors\X\XConnector;
use App\Enums\ChannelStatus;
use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Models\PublishStep;
use App\Posts\PostValidator;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Posts\Support\BuildsPosts;
use Tests\Feature\Posts\Support\SocialChannels;

uses(BuildsPosts::class, SocialChannels::class);

/*
| The real X connector, driven by the engine, against `Http::fake`. No
| request ever leaves the test.
*/
beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->fakeMedia();
    Http::preventStrayRequests();
    config(['publishing.jitter' => 0]);

    $this->sent = fn (string $path) => Http::recorded(fn (Request $request) => str_contains($request->url(), $path))->map(fn ($pair) => $pair[0])->values();
    $this->part = fn (Request $request, string $name) => collect($request->data())->firstWhere('name', $name);
    $this->steps = fn ($target) => PublishStep::query()->where('post_target_id', $target->id)->orderBy('seq')->pluck('step_key')->all();
});

const X_API = 'https://api.x.com/2';

/*
| Counting
*/
it('counts text the way X does', function (string $text, int $expected) {
    expect(WeightedText::length($text))->toBe($expected);
})->with([
    // The worked examples of X's "Counting characters" page.
    'one emoji' => ['👾', 2],
    'emoji with a skin tone' => ['🙋🏽', 2],
    'emoji joined with ZWJ' => ['👨‍🎤', 2],
    'family of four' => ['👨‍👩‍👧‍👦', 2],
    'a short URL' => ['https://example.com', 23],
    'a long URL' => ['https://example.com/very/long/path', 23],
    'café, decomposed' => ["cafe\u{0301}", 4],
    'text with an emoji' => ['Hello, world! 👋', 16],
    // The weights of twitter-text's configuration v3.
    '280 latin letters' => [str_repeat('a', 280), 280],
    '140 CJK characters' => [str_repeat('中', 140), 280],
    'typographic quotes and a dash are light' => ['“quote” — ok', 12],
    'an ellipsis is not' => ['…', 2],
    'a flag' => ['🇲🇾', 2],
    'a keycap' => ['1️⃣', 2],
    'a heart with emoji presentation' => ['❤️', 2],
    // URLs.
    'punctuation after a URL is text' => ['Read https://example.com/a?b=c.', 29],
    'a domain without a protocol is a URL' => ['see example.com now', 31],
    'a bare name.cc is not' => ['Ok.so we go', 11],
    'an email address is not' => ['mail me@example.com', 19],
    'balanced brackets stay in the URL' => ['(https://en.wikipedia.org/wiki/Foo_(bar))', 25],
    'CJK ends a URL' => ['日本語https://example.com/日本', 33],
    'nothing' => ['', 0],
]);

it('says X counts by weight and refuses a text that is too long as X counts it', function () {
    $channel = $this->xChannel($this->team);
    $type = app(XConnector::class)->manifest()->postType('feed');

    expect($type->countBy)->toBe('weighted')->and($type->textMax)->toBe(280)->and($type->mediaMax)->toBe(4);

    // 250 letters and two long links: 250 + 1 + 23 + 1 + 23 = 298 for X, far more in characters.
    $text = str_repeat('a', 250).' https://example.com/'.str_repeat('p', 80).' https://example.org/'.str_repeat('q', 80);
    $report = app(PostValidator::class)->validate($this->draft($this->user, $this->team, [$channel], $text));
    $issue = collect($report->toArray()['issues'])->firstWhere('code', 'text_too_long');

    expect($issue['limit'])->toBe(280)->and($issue['actual'])->toBe(298);

    // 140 CJK characters fit exactly; one more does not.
    $fits = app(PostValidator::class)->validate($this->draft($this->user, $this->team, [$channel], str_repeat('中', 140)));
    $over = app(PostValidator::class)->validate($this->draft($this->user, $this->team, [$channel], str_repeat('中', 141)));

    expect($fits->toArray()['issues'])->toBe([])
        ->and(collect($over->toArray()['issues'])->pluck('code')->all())->toBe(['text_too_long']);
});

it('lets a subscriber write long posts and keeps an account without media.write to text', function () {
    $connector = app(XConnector::class);
    $premium = $this->xChannel($this->team, ['external_id' => '1', 'metadata' => ['subscription_type' => 'Premium']]);
    $textOnly = $this->xChannel($this->team, ['external_id' => '2', 'scopes' => ['tweet.read', 'tweet.write', 'users.read', 'offline.access']]);

    expect($connector->channelLimits($this->contextFor($premium)))->toBe(['text_max' => 25000])
        ->and($connector->channelLimits($this->contextFor($textOnly))['media_max'])->toBe(0);

    $image = $this->media->add($this->team);
    $report = app(PostValidator::class)->validate($this->draft($this->user, $this->team, [$textOnly], 'With a picture', ['media' => [['media_id' => $image]]]))->toArray();

    expect($report['issues'])->toHaveCount(1)
        ->and($report['issues'][0]['code'])->toBe('too_many_media')
        ->and($report['issues'][0]['message'])->toContain('Reconnect')
        ->and($report['channels'][0]['limits']['media_max'])->toBe(0);
});

/*
| Validation
*/
it('refuses what X cannot take while planning', function (array $media, array $options, string $text, string $reason) {
    $files = array_map(fn (array $file) => new PublishMedia('m', 'https://media.test/m', ...$file), $media);

    expect(fn () => app(XConnector::class)->plan(new PublishRequest('pt_1', $text, $files, $options)))
        ->toThrow(fn (ConnectorException $e) => expect($e->reason)->toBe($reason)->and($e->kind)->toBe(ErrorKind::InvalidInput));
})->with([
    'nothing to post' => [[], [], '  ', 'text_required'],
    'five images' => [array_fill(0, 5, ['image/jpeg', 100]), [], 'Hi', 'too_many_media'],
    'a video with an image' => [[['video/mp4', 100], ['image/jpeg', 100]], [], 'Hi', 'media_mix_not_supported'],
    'two GIFs' => [[['image/gif', 100], ['image/gif', 100]], [], 'Hi', 'media_mix_not_supported'],
    'an image over 5 MB' => [[['image/png', 6 * 1048576]], [], 'Hi', 'media_too_large'],
    'a GIF over 15 MB' => [[['image/gif', 16 * 1048576]], [], 'Hi', 'media_too_large'],
    'a video over 512 MB' => [[['video/mp4', 513 * 1048576]], [], 'Hi', 'media_too_large'],
    'a video of unknown size' => [[['video/mp4', null]], [], 'Hi', 'media_not_ready'],
    'a WebM video' => [[['video/webm', 100]], [], 'Hi', 'media_type_not_supported'],
    'a PDF' => [[['application/pdf', 100]], [], 'Hi', 'media_type_not_supported'],
    'an unknown reply setting' => [[], ['reply_settings' => 'nobody'], 'Hi', 'option_invalid'],
    'a thread part with nothing in it' => [[], ['chain' => [['text' => '', 'media' => []]]], 'Hi', 'text_required'],
]);

it('keeps the plan stable and splits a video into batches of segments', function () {
    $connector = app(XConnector::class);
    $image = new PublishMedia('m1', 'https://media.test/m1', 'image/jpeg', 2048);
    // 9 MB = 9 segments of 1 MB = 3 batches of at most 4.
    $video = new PublishMedia('m2', 'https://media.test/m2', 'video/mp4', 9 * 1048576);
    $request = new PublishRequest('pt_1', 'One', [$image], ['chain' => [['text' => 'Two', 'media' => [$video]], ['text' => 'Three', 'media' => []]]]);

    $keys = fn () => array_map(fn (Step $step) => $step->key, $connector->plan($request)->steps);

    expect($keys())->toBe($keys())->toBe([
        'media:0:upload', 'create_post',
        'thread:1:media:0:init', 'thread:1:media:0:append:0', 'thread:1:media:0:append:1', 'thread:1:media:0:append:2',
        'thread:1:media:0:finalize', 'thread:1:media:0:status', 'thread:1',
        'thread:2',
    ]);

    $repeatable = collect($connector->plan($request)->steps)->mapWithKeys(fn (Step $step) => [$step->key => $step->repeatable]);

    // Only creating a post could post twice.
    expect($repeatable->filter(fn (bool $value) => ! $value)->keys()->all())->toBe(['create_post', 'thread:1', 'thread:2']);
});

/*
| Publishing
*/
it('publishes a text post with who can reply', function () {
    $channel = $this->xChannel($this->team);

    Http::fake([X_API.'/tweets' => Http::response(['data' => ['id' => '1790000000000000001', 'text' => 'Hello X']], 201)]);

    $post = $this->dueWithOptions($this->user, $this->team, $channel, 'Hello X', ['reply_settings' => 'following']);
    $this->tick();

    $target = $this->target($post);
    $sent = ($this->sent)('/tweets')->sole();

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->external_id)->toBe('1790000000000000001')
        ->and($target->external_url)->toBe('https://x.com/ada/status/1790000000000000001')
        ->and($sent->data())->toBe(['text' => 'Hello X', 'reply_settings' => 'following'])
        ->and($sent->header('Authorization')[0])->toBe('Bearer x-access');
});

it('publishes images: one upload each, alt text as metadata, then the post with the media ids', function () {
    $channel = $this->xChannel($this->team);
    $first = $this->media->add($this->team, 'image/jpeg', 12, 'JPEG-BYTES-1');
    $second = $this->media->add($this->team, 'image/png', 11, 'PNG-BYTES-2');

    Http::fake([
        X_API.'/media/upload' => Http::sequence()->push(['data' => ['id' => '111', 'media_key' => '3_111']])->push(['data' => ['id' => '222']]),
        X_API.'/media/metadata' => Http::response(['data' => ['id' => '111']]),
        X_API.'/tweets' => Http::response(['data' => ['id' => '1790000000000000002']], 201),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Two pictures', extra: [
        'media' => [['media_id' => $first, 'alt_text' => 'A sunset over the sea'], ['media_id' => $second]],
    ]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);
    $uploads = ($this->sent)('/media/upload');

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and(($this->steps)($target))->toBe(['media:0:upload', 'media:1:upload', 'create_post'])
        ->and($uploads)->toHaveCount(2)
        ->and($uploads[0]->isMultipart())->toBeTrue()
        ->and(($this->part)($uploads[0], 'media')['contents'])->toBe('JPEG-BYTES-1')
        ->and(($this->part)($uploads[0], 'media_category')['contents'])->toBe('tweet_image')
        ->and(($this->part)($uploads[1], 'media')['contents'])->toBe('PNG-BYTES-2');

    // Only the image that has alt text gets metadata.
    expect(($this->sent)('/media/metadata')->sole()->data())->toBe(['id' => '111', 'metadata' => ['alt_text' => ['text' => 'A sunset over the sea']]])
        ->and(($this->sent)('/tweets')->sole()->data())->toBe(['text' => 'Two pictures', 'media' => ['media_ids' => ['111', '222']]]);
});

it('still posts when X refuses the alt text', function () {
    $channel = $this->xChannel($this->team);
    $image = $this->media->add($this->team, 'image/jpeg', 12, 'JPEG-BYTES-1', alt: 'From the library');

    Http::fake([
        X_API.'/media/upload' => Http::response(['data' => ['id' => '111']]),
        X_API.'/media/metadata' => Http::response(['title' => 'Invalid Request', 'detail' => 'nope'], 400),
        X_API.'/tweets' => Http::response(['data' => ['id' => '1790000000000000003']], 201),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'One picture', extra: ['media' => [['media_id' => $image]]]);
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and(PublishStep::query()->where('step_key', 'media:0:upload')->sole()->result['data'])->toBe(['id' => '111', 'alt' => false]);
});

it('uploads a video in order: initialize, every segment, finalize, wait for processing, then the post', function () {
    $channel = $this->xChannel($this->team);
    // 5 MB + 10 bytes: six segments, the last of 10 bytes.
    $bytes = str_repeat('A', 1048576).str_repeat('B', 1048576).str_repeat('C', 1048576).str_repeat('D', 1048576).str_repeat('E', 1048576).'TAIL-BYTES';
    $video = $this->media->add($this->team, 'video/mp4', strlen($bytes), $bytes);

    Http::fake([
        X_API.'/media/upload/initialize' => Http::response(['data' => ['id' => '777', 'expires_after_secs' => 86400]]),
        X_API.'/media/upload/777/append' => Http::response(['data' => ['expires_at' => 1]]),
        X_API.'/media/upload/777/finalize' => Http::response(['data' => ['id' => '777', 'processing_info' => ['state' => 'pending', 'check_after_secs' => 4]]]),
        X_API.'/media/upload?*' => Http::sequence()
            ->push(['data' => ['id' => '777', 'processing_info' => ['state' => 'in_progress', 'check_after_secs' => 7, 'progress_percent' => 40]]])
            ->push(['data' => ['id' => '777', 'processing_info' => ['state' => 'succeeded']]]),
        X_API.'/tweets' => Http::response(['data' => ['id' => '1790000000000000004']], 201),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'A video', extra: ['media' => [['media_id' => $video]]]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);

    // X is still processing: nothing is posted, and no worker is held.
    expect($target->status)->toBe(PostTargetStatus::Processing)
        // Finalize said check_after_secs 4: waited as told, STATUS not called yet.
        ->and((int) round(now()->diffInSeconds($target->due_at)))->toBe(4)
        ->and(($this->sent)('/upload?'))->toHaveCount(0)
        ->and(($this->sent)('/tweets'))->toHaveCount(0);

    $this->travel(5)->seconds();
    $this->tick();

    // The first STATUS call: still in progress, asks for 7 more seconds.
    expect($this->target($post)->status)->toBe(PostTargetStatus::Processing)
        ->and((int) round(now()->diffInSeconds($this->target($post)->due_at)))->toBe(7);

    $this->travel(8)->seconds();
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and(($this->steps)($target))->toBe(['media:0:init', 'media:0:append:0', 'media:0:append:1', 'media:0:finalize', 'media:0:status', 'create_post']);

    expect(($this->sent)('/initialize')->sole()->data())->toBe(['media_type' => 'video/mp4', 'total_bytes' => 5242890, 'media_category' => 'tweet_video']);

    // Every segment once, in order, although the target was run twice.
    $appends = ($this->sent)('/append');

    expect($appends->map(fn (Request $request) => ($this->part)($request, 'segment_index')['contents'])->all())->toBe(['0', '1', '2', '3', '4', '5'])
        ->and(($this->part)($appends[1], 'media')['contents'])->toBe(str_repeat('B', 1048576))
        ->and(($this->part)($appends[5], 'media')['contents'])->toBe('TAIL-BYTES')
        ->and(($this->sent)('/finalize'))->toHaveCount(1)
        ->and(($this->sent)('/media/upload?'))->toHaveCount(2)
        ->and(($this->sent)('/media/upload?')[0]['media_id'])->toBe('777')
        ->and(($this->sent)('/tweets')->sole()->data())->toBe(['text' => 'A video', 'media' => ['media_ids' => ['777']]]);

    // The order on the wire.
    $order = Http::recorded()->map(fn ($pair) => preg_replace('~^.*/2/~', '', strtok($pair[0]->url(), '?')))->unique()->values()->all();

    expect($order)->toBe(['media/upload/initialize', 'media/upload/777/append', 'media/upload/777/finalize', 'media/upload', 'tweets']);
});

it('resumes a video upload at the batch that failed, without starting over', function () {
    $channel = $this->xChannel($this->team);
    $bytes = str_repeat('x', 6 * 1048576);
    $video = $this->media->add($this->team, 'video/mp4', strlen($bytes), $bytes);

    Http::fake([
        X_API.'/media/upload/initialize' => Http::response(['data' => ['id' => '888']]),
        X_API.'/media/upload/888/append' => Http::sequence()
            ->push([], 200)->push([], 200)->push([], 200)->push([], 200)   // batch 0
            ->push(['title' => 'Service Unavailable'], 503)                // batch 1 fails on its first segment
            ->push([], 200)->push([], 200),                                // batch 1 again
        X_API.'/media/upload/888/finalize' => Http::response(['data' => ['id' => '888']]),
        X_API.'/tweets' => Http::response(['data' => ['id' => '1790000000000000005']], 201),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'A video', extra: ['media' => [['media_id' => $video]]]);
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying);

    $this->travel(61)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and(($this->sent)('/initialize'))->toHaveCount(1)
        ->and(($this->sent)('/append')->map(fn (Request $request) => ($this->part)($request, 'segment_index')['contents'])->all())
        ->toBe(['0', '1', '2', '3', '4', '4', '5'])
        // No processing info on finalize: usable right away, no status call.
        ->and(($this->sent)('/media/upload?'))->toHaveCount(0)
        ->and(($this->sent)('/tweets'))->toHaveCount(1);
});

it('starts a new upload when X has dropped the one it was sending to', function () {
    $channel = $this->xChannel($this->team);
    $bytes = str_repeat('x', 6 * 1048576);
    $video = $this->media->add($this->team, 'video/mp4', strlen($bytes), $bytes);

    Http::fake([
        X_API.'/media/upload/initialize' => Http::sequence()->push(['data' => ['id' => '888']])->push(['data' => ['id' => '889']]),
        // The first upload is gone when the second batch starts.
        X_API.'/media/upload/888/append' => Http::sequence()->push([], 200)->push([], 200)->push([], 200)->push([], 200)->push(['title' => 'Not Found'], 404),
        X_API.'/media/upload/889/append' => Http::response([]),
        X_API.'/media/upload/889/finalize' => Http::response(['data' => ['id' => '889']]),
        X_API.'/tweets' => Http::response(['data' => ['id' => '1790000000000000006']], 201),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'A video', extra: ['media' => [['media_id' => $video]]]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Retrying)
        ->and($target->attempts)->toBe(0)
        ->and($target->error_detail['restart_from'])->toBe('media:0:init')
        // The dead upload is out of the checkpoint.
        ->and(($this->steps)($target))->toBe([]);

    $this->travel(6)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and(($this->sent)('/initialize'))->toHaveCount(2)
        ->and(($this->sent)('/889/append')->map(fn (Request $request) => ($this->part)($request, 'segment_index')['contents'])->all())->toBe(['0', '1', '2', '3', '4', '5'])
        ->and(($this->sent)('/tweets')->sole()->data())->toBe(['text' => 'A video', 'media' => ['media_ids' => ['889']]]);
});

it('fails the post when X cannot process the video', function () {
    $channel = $this->xChannel($this->team);
    $video = $this->media->add($this->team, 'video/mp4', 10, 'VIDEO-BYTE');

    Http::fake([
        X_API.'/media/upload/initialize' => Http::response(['data' => ['id' => '999']]),
        X_API.'/media/upload/999/append' => Http::response([]),
        X_API.'/media/upload/999/finalize' => Http::response(['data' => ['id' => '999', 'processing_info' => ['state' => 'pending', 'check_after_secs' => 1]]]),
        X_API.'/media/upload?*' => Http::response(['data' => ['processing_info' => ['state' => 'failed', 'error' => ['message' => 'Unsupported codec']]]]),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'A video', extra: ['media' => [['media_id' => $video]]]);
    $this->makeDue($post);
    $this->tick();

    // Finalize asked for 1 second: no STATUS call before that.
    expect($this->target($post)->status)->toBe(PostTargetStatus::Processing);

    $this->travel(2)->seconds();
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Failed)
        ->and($target->error_code)->toBe('media_rejected')
        ->and($target->error_message)->toContain('Unsupported codec');
});

it('publishes a thread as a reply chain, in order', function () {
    $channel = $this->xChannel($this->team);
    $image = $this->media->add($this->team, 'image/jpeg', 12, 'JPEG-BYTES-1');

    Http::fake([
        X_API.'/media/upload' => Http::response(['data' => ['id' => '333']]),
        X_API.'/tweets' => Http::sequence()
            ->push(['data' => ['id' => '9001']], 201)
            ->push(['data' => ['id' => '9002']], 201)
            ->push(['data' => ['id' => '9003']], 201),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'One', extra: [
        'chain' => [['text' => 'Two', 'media' => [['media_id' => $image]]], ['text' => 'Three']],
    ]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);
    $posts = ($this->sent)('/tweets');

    // The target is the first post of the thread.
    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->external_id)->toBe('9001')
        ->and($target->external_url)->toBe('https://x.com/ada/status/9001')
        ->and(($this->steps)($target))->toBe(['create_post', 'thread:1:media:0:upload', 'thread:1', 'thread:2'])
        ->and($posts[0]->data())->toBe(['text' => 'One'])
        ->and($posts[1]->data())->toBe(['text' => 'Two', 'media' => ['media_ids' => ['333']], 'reply' => ['in_reply_to_tweet_id' => '9001']])
        ->and($posts[2]->data())->toBe(['text' => 'Three', 'reply' => ['in_reply_to_tweet_id' => '9002']]);
});

it('resumes a thread in the middle after X refused a part', function () {
    $channel = $this->xChannel($this->team);

    Http::fake([
        X_API.'/tweets' => Http::sequence()
            ->push(['data' => ['id' => '9101']], 201)
            ->push(['title' => 'Forbidden', 'detail' => 'You are not allowed to create a Tweet with duplicate content.', 'status' => 403], 403)
            ->push(['data' => ['id' => '9102']], 201),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'One', extra: ['chain' => [['text' => 'Two']]]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Failed)->and($target->error_code)->toBe('duplicate_content');

    app(RetryTarget::class)->handle($this->user, $post, $target);
    $this->makeDue($post);
    $this->tick();

    $posts = ($this->sent)('/tweets');

    // The first post is not sent again; the second replies to it.
    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($posts)->toHaveCount(3)
        ->and($posts[2]->data())->toBe(['text' => 'Two', 'reply' => ['in_reply_to_tweet_id' => '9101']]);
});

/*
| Failures
*/
it('waits for the reset time X gives when the account is rate limited', function () {
    $channel = $this->xChannel($this->team);

    Http::fake([
        X_API.'/tweets' => Http::sequence()
            ->push(['title' => 'Too Many Requests', 'status' => 429], 429, [
                'x-rate-limit-remaining' => '0',
                'x-rate-limit-reset' => (string) now()->addMinutes(9)->getTimestamp(),
            ])
            ->push(['data' => ['id' => '9201']], 201),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Retrying)
        ->and($target->error_code)->toBe('platform_rate_limited')
        ->and((int) round(now()->diffInSeconds($target->due_at)))->toBe(540)
        ->and($target->attempts)->toBe(0)
        ->and($channel->fresh()->rate_limited_until)->not->toBeNull();

    $this->travel(541)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published);
});

it('waits for the daily cap when that is what ran out', function () {
    $channel = $this->xChannel($this->team);

    Http::fake([X_API.'/tweets' => Http::response(['title' => 'Too Many Requests'], 429, [
        'x-rate-limit-remaining' => '12',
        'x-rate-limit-reset' => (string) now()->addMinutes(5)->getTimestamp(),
        'x-user-limit-24hour-remaining' => '0',
        'x-user-limit-24hour-reset' => (string) now()->addHours(6)->getTimestamp(),
    ])]);

    $post = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($post);
    $this->tick();

    expect((int) round(now()->diffInSeconds($this->target($post)->due_at)))->toBe(21600);
});

it('refreshes a refused token once and posts', function () {
    $channel = $this->xChannel($this->team);

    Http::fake([
        X_API.'/tweets' => Http::sequence()
            ->push(['title' => 'Unauthorized', 'status' => 401], 401)
            ->push(['data' => ['id' => '9301']], 201),
        X_API.'/oauth2/token' => Http::response(['access_token' => 'x-access-2', 'refresh_token' => 'x-refresh-2', 'expires_in' => 7200]),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($post);
    $this->tick();

    $posts = ($this->sent)('/tweets');

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($posts[1]->header('Authorization')[0])->toBe('Bearer x-access-2')
        ->and(($this->sent)('/oauth2/token')->sole()['refresh_token'])->toBe('x-refresh')
        // The new single-use refresh token is the one kept.
        ->and($this->contextFor($channel)->tokens->refreshToken)->toBe('x-refresh-2');
});

it('holds the post and asks for a reconnect when the refresh token is spent', function () {
    $channel = $this->xChannel($this->team);

    Http::fake([
        X_API.'/tweets' => Http::response(['title' => 'Unauthorized'], 401),
        X_API.'/oauth2/token' => Http::response(['error' => 'invalid_request', 'error_description' => 'Value passed for the token was invalid.'], 400),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($post);
    $this->tick();

    expect($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($this->target($post)->status)->toBe(PostTargetStatus::Scheduled)
        ->and($this->target($post)->hold_reason)->toBe(HoldReason::ChannelReconnectRequired);
});

it('holds the post without touching the channel when the app\'s X plan ran out', function () {
    $channel = $this->xChannel($this->team);

    Http::fake([X_API.'/tweets' => Http::response(['title' => 'CreditsDepleted', 'detail' => 'Your enrolled account does not have any credits to fulfill this request.', 'type' => 'https://api.twitter.com/2/problems/credits'], 402)]);

    $post = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($post);
    $this->tick();

    expect($channel->fresh()->status)->toBe(ChannelStatus::Active)
        ->and($this->target($post)->status)->toBe(PostTargetStatus::Scheduled)
        ->and($this->target($post)->hold_reason)->toBe(HoldReason::AppCredentials);
});

/*
| Reconcile
*/
it('finds a post that went out before a crash instead of posting it twice', function () {
    $channel = $this->xChannel($this->team);

    Http::fake([
        X_API.'/tweets' => Http::sequence()
            ->push(['title' => 'Bad Gateway'], 502)   // the answer was lost; X did create the post
            ->push(['data' => ['id' => 'must-not-happen']], 201),
        X_API.'/users/2244994945/tweets*' => Http::response(['data' => [
            // A reply of the account with the same words belongs to another conversation.
            ['id' => '9400', 'conversation_id' => '8000', 'text' => 'Launch day &amp; more https://t.co/abc123'],
            ['id' => '9401', 'conversation_id' => '9401', 'text' => 'Launch day &amp; more https://t.co/abc123'],
        ], 'meta' => ['result_count' => 2]]),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Launch day & more https://zenister.ai/blog/launch');
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying);

    $this->travel(61)->seconds();
    $this->tick();

    $target = $this->target($post);
    $asked = ($this->sent)('/users/2244994945/tweets')->sole();

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->external_id)->toBe('9401')
        ->and(($this->sent)('/2/tweets'))->toHaveCount(1)
        ->and($asked['tweet.fields'])->toBe('created_at,conversation_id')
        ->and($asked['start_time'])->toBe(now()->subSeconds(61)->subMinutes(2)->utc()->format('Y-m-d\TH:i:s\Z'));
});

it('posts after a lost answer when X shows the post is not there, and gives up when X will not say', function () {
    $connector = app(XConnector::class);
    $channel = $this->xChannel($this->team);
    $context = $this->contextFor($channel);
    $request = new PublishRequest('pt_1', 'One', [], ['chain' => [['text' => 'Two', 'media' => []]]]);
    [$first, $second] = $connector->plan($request)->steps;
    $asked = fn (Step $step) => new Step($step->key, false, [...$step->payload, 'started_at' => now()->subSeconds(30)->toIso8601String()]);
    $done = (new Checkpoint)->with('create_post', ['id' => '9501']);

    Http::fake([X_API.'/users/2244994945/tweets*' => Http::sequence()
        ->push(['meta' => ['result_count' => 0]])
        // The second part: found in the first post's conversation, and it is not the first post itself.
        ->push(['data' => [['id' => '9501', 'conversation_id' => '9501', 'text' => 'One'], ['id' => '9502', 'conversation_id' => '9501', 'text' => 'Two']]])
        // The app's tier does not allow reading.
        ->push(['title' => 'Forbidden', 'reason' => 'client-not-enrolled'], 403)
        // Limited: ask again later, never guess.
        ->push([], 429, ['x-rate-limit-remaining' => '0', 'x-rate-limit-reset' => (string) now()->addMinutes(3)->getTimestamp()]),
    ]);

    expect($connector->reconcile($asked($first), $request, $context, new Checkpoint)->status)->toBe(StepResult::ABSENT);

    $found = $connector->reconcile($asked($second), $request, $context, $done);

    expect($found->status)->toBe(StepResult::PUBLISHED)
        ->and($found->externalId)->toBe('9501')
        ->and($found->data)->toBe(['id' => '9502'])
        ->and($connector->reconcile($asked($first), $request, $context, new Checkpoint))->toBeNull()
        ->and(fn () => $connector->reconcile($asked($first), $request, $context, new Checkpoint))
        ->toThrow(fn (RateLimited $e) => expect($e->retryAfter)->toBe(180))
        // Without knowing when the step started, it cannot tell.
        ->and($connector->reconcile($first, $request, $context, new Checkpoint))->toBeNull();
});

/*
| Delete, health, revoke
*/
it('deletes a post, and a post that is already gone is fine', function () {
    $connector = app(XConnector::class);
    $context = $this->contextFor($this->xChannel($this->team));

    Http::fake([
        X_API.'/tweets/9601' => Http::response(['data' => ['deleted' => true]]),
        X_API.'/tweets/9602' => Http::response(['title' => 'Not Found'], 404),
    ]);

    $connector->delete('9601', $context);
    $connector->delete('9602', $context);

    expect(($this->sent)('/tweets/')->map(fn (Request $request) => $request->method())->all())->toBe(['DELETE', 'DELETE'])
        ->and(fn () => $connector->delete('../users/me', $context))->toThrow(PermanentError::class);
});

it('reads the live profile with the subscription, and revokes the refresh token on disconnect', function () {
    $connector = app(XConnector::class);
    $channel = $this->xChannel($this->team, tokens: new TokenSet('x-access', 'x-refresh', CarbonImmutable::now()->addHour(), refreshable: true));

    Http::fake([
        X_API.'/users/me*' => Http::response(['data' => ['id' => '2244994945', 'name' => 'Ada L.', 'username' => 'ada', 'subscription_type' => 'Premium']]),
        X_API.'/oauth2/revoke' => Http::response(['revoked' => true]),
    ]);

    $profile = $connector->health($this->contextFor($channel));

    expect($profile->name)->toBe('Ada L.')->and($profile->metadata['subscription_type'])->toBe('Premium');

    app(DisconnectChannel::class)->handle($channel);

    $revoke = ($this->sent)('/oauth2/revoke')->sole();

    expect($revoke['token'])->toBe('x-refresh')
        ->and($revoke['token_type_hint'])->toBe('refresh_token')
        ->and($revoke->header('Authorization')[0])->toBe('Basic '.base64_encode('x-client-id:x-client-secret-0123'))
        ->and($channel->fresh()->status)->toBe(ChannelStatus::Disconnected);
});
