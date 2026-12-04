<?php

use App\Actions\Posts\SchedulePost;
use App\Connectors\Pinterest\PinterestConnector;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepResult;
use App\Enums\ChannelStatus;
use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Exceptions\Posts\PostValidationFailed;
use App\Models\PublishStep;
use App\Posts\PostValidator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Posts\Support\BuildsPosts;
use Tests\Feature\Posts\Support\SocialChannels;

uses(BuildsPosts::class, SocialChannels::class);

/*
| The real Pinterest connector, driven by the engine, against `Http::fake`.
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

const PIN = 'https://api.pinterest.com/v5';

it('does not let a Pin be scheduled without a board', function () {
    $channel = $this->pinterestChannel($this->team);
    $image = $this->media->add($this->team);
    $validate = fn (array $options) => app(PostValidator::class)->validate($this->draft($this->user, $this->team, [$channel], 'A pin', [
        'media' => [['media_id' => $image]],
        'targets' => [['channel_id' => $channel->id, 'options' => $options]],
    ]))->toArray();

    $missing = $validate([]);

    expect($missing['issues'])->toHaveCount(1)
        ->and($missing['issues'][0])->toMatchArray(['code' => 'option_required', 'field' => 'options.board_id', 'severity' => 'error'])
        ->and($missing['channels'][0]['post_type'])->toBe('pin')
        ->and($missing['channels'][0]['limits'])->toMatchArray(['text_max' => 800, 'media_min' => 1, 'media_max' => 5])
        ->and($validate(['board_id' => '901'])['issues'])->toBe([]);

    // Scheduling is refused for the same reason.
    $post = $this->draft($this->user, $this->team, [$channel], 'A pin', ['media' => [['media_id' => $image]]]);

    expect(fn () => app(SchedulePost::class)->handle($this->user, $post, now()->addHour()->toIso8601String()))
        ->toThrow(PostValidationFailed::class);
});

it('refuses what Pinterest cannot take while planning', function (array $media, array $options, string $reason) {
    $files = array_map(fn (array $file) => new PublishMedia('m', 'https://media.test/m', ...$file), $media);

    expect(fn () => app(PinterestConnector::class)->plan(new PublishRequest('pt_1', 'A pin', $files, $options, 'pin')))
        ->toThrow(fn (ConnectorException $e) => expect($e->reason)->toBe($reason));
})->with([
    'no media' => [[], ['board_id' => '901'], 'media_required'],
    'six images' => [array_fill(0, 6, ['image/jpeg', 100]), ['board_id' => '901'], 'too_many_media'],
    'a video with an image' => [[['video/mp4', 100], ['image/jpeg', 100]], ['board_id' => '901'], 'media_mix_not_supported'],
    'a WebM video' => [[['video/webm', 100]], ['board_id' => '901'], 'media_type_not_supported'],
    'an image over 20 MB' => [[['image/jpeg', 21 * 1048576]], ['board_id' => '901'], 'media_too_large'],
    'a board that is no board' => [[['image/jpeg', 100]], ['board_id' => '../pins'], 'option_invalid'],
    'a title over 100 characters' => [[['image/jpeg', 100]], ['board_id' => '901', 'title' => str_repeat('t', 101)], 'option_invalid'],
    'a link that is no address' => [[['image/jpeg', 100]], ['board_id' => '901', 'link' => 'javascript:alert(1)'], 'option_invalid'],
    'an alt text over 500 characters' => [[['image/jpeg', 100]], ['board_id' => '901', 'alt_text' => str_repeat('a', 501)], 'option_invalid'],
    'a negative cover time' => [[['video/mp4', 100]], ['board_id' => '901', 'cover_image_key_frame_time' => -1], 'option_invalid'],
]);

it('publishes an image Pin to the chosen board with title, link and alt text', function () {
    $channel = $this->pinterestChannel($this->team);
    $image = $this->media->add($this->team, 'image/jpeg', 10, 'JPEG-BYTES', alt: 'A bowl of soup');

    Http::fake([PIN.'/pins' => Http::response(['id' => '813744226420795884', 'board_id' => '901'], 201)]);

    $post = $this->dueWithOptions($this->user, $this->team, $channel, 'The best soup', [
        'board_id' => '901', 'board_section_id' => 's1', 'title' => 'Soup', 'link' => 'https://zenister.ai/soup',
    ], ['media' => [['media_id' => $image]]]);
    $this->tick();

    $target = $this->target($post);
    $sent = ($this->sent)('/pins')->sole();

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->external_id)->toBe('813744226420795884')
        ->and($target->external_url)->toBe('https://www.pinterest.com/pin/813744226420795884/')
        ->and(($this->steps)($target))->toBe(['create_pin'])
        ->and($sent->data())->toBe([
            'board_id' => '901',
            'board_section_id' => 's1',
            'title' => 'Soup',
            'description' => 'The best soup',
            'link' => 'https://zenister.ai/soup',
            'alt_text' => 'A bowl of soup',
            'media_source' => ['source_type' => 'image_base64', 'content_type' => 'image/jpeg', 'data' => base64_encode('JPEG-BYTES')],
        ])
        ->and($sent->header('Authorization')[0])->toBe('Bearer pin-access');
});

it('lets Pinterest fetch an image it does not take inline, and publishes several images as a carousel', function () {
    $channel = $this->pinterestChannel($this->team);
    $webp = $this->media->add($this->team, 'image/webp', 10, 'WEBP-BYTES');
    $first = $this->media->add($this->team, 'image/png', 5, 'PNG-1', alt: 'First');
    $second = $this->media->add($this->team, 'image/jpeg', 6, 'JPEG-2');

    Http::fake([PIN.'/pins' => Http::sequence()->push(['id' => '1'], 201)->push(['id' => '2'], 201)]);

    $this->dueWithOptions($this->user, $this->team, $channel, 'By address', ['board_id' => '901'], ['media' => [['media_id' => $webp]]]);
    $this->tick();
    $this->dueWithOptions($this->user, $this->team, $channel, 'A carousel', ['board_id' => '901', 'title' => 'Steps'], ['media' => [['media_id' => $first], ['media_id' => $second]]]);
    $this->tick();

    $pins = ($this->sent)('/pins');

    expect($pins[0]['media_source'])->toBe(['source_type' => 'image_url', 'url' => "https://media.test/{$webp}"])
        ->and($pins[1]['media_source'])->toBe(['source_type' => 'multiple_image_base64', 'items' => [
            ['content_type' => 'image/png', 'data' => base64_encode('PNG-1'), 'title' => 'Steps', 'description' => 'First'],
            ['content_type' => 'image/jpeg', 'data' => base64_encode('JPEG-2'), 'title' => 'Steps'],
        ]]);
});

it('publishes a video Pin: registers, uploads the file with the given form fields, waits, then pins', function () {
    $channel = $this->pinterestChannel($this->team);
    $video = $this->media->add($this->team, 'video/mp4', 11, 'VIDEO-BYTES');

    Http::fake([
        PIN.'/media' => Http::response(['media_id' => '5092492', 'media_type' => 'video', 'upload_url' => 'https://pinterest-media-upload.s3-accelerate.amazonaws.com/', 'upload_parameters' => [
            'x-amz-date' => '20261125T000000Z', 'x-amz-signature' => 'sig', 'key' => 'uploads/aa/bb/5092492', 'policy' => 'p', 'Content-Type' => 'multipart/form-data',
        ]], 201),
        'https://pinterest-media-upload.s3-accelerate.amazonaws.com/' => Http::response('', 204),
        PIN.'/media/5092492' => Http::sequence()->push(['media_id' => '5092492', 'status' => 'processing'])->push(['media_id' => '5092492', 'status' => 'succeeded']),
        PIN.'/pins' => Http::response(['id' => '777'], 201),
    ]);

    $post = $this->dueWithOptions($this->user, $this->team, $channel, 'Watch this', ['board_id' => '901', 'cover_image_key_frame_time' => 3], ['media' => [['media_id' => $video]]]);
    $this->tick();

    $target = $this->target($post);

    // Pinterest is still processing: no Pin yet, and no worker is held.
    expect($target->status)->toBe(PostTargetStatus::Processing)
        ->and((int) round(now()->diffInSeconds($target->due_at)))->toBe(10)
        ->and(($this->sent)('/pins'))->toHaveCount(0);

    $this->travel(11)->seconds();
    $this->tick();

    $target = $this->target($post);
    $upload = ($this->sent)('amazonaws.com')->sole();
    $names = collect($upload->data())->pluck('name')->all();

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and(($this->steps)($target))->toBe(['media:0:upload', 'media:0:ready', 'create_pin'])
        ->and(($this->sent)('/v5/media')->first()->data())->toBe(['media_type' => 'video'])
        // Registered and uploaded once, although the target was run twice.
        ->and(($this->sent)('/v5/media')->filter(fn (Request $request) => $request->method() === 'POST'))->toHaveCount(1)
        // The form fields first, the file last, and no token for the storage service.
        ->and($names)->toBe(['x-amz-date', 'x-amz-signature', 'key', 'policy', 'Content-Type', 'file'])
        ->and((string) ($this->part)($upload, 'file')['contents'])->toBe('VIDEO-BYTES')
        ->and($upload->hasHeader('Authorization'))->toBeFalse()
        ->and(($this->sent)('/v5/media/5092492'))->toHaveCount(2)
        ->and(($this->sent)('/pins')->sole()['media_source'])->toBe(['source_type' => 'video_id', 'media_id' => '5092492', 'cover_image_key_frame_time' => 3]);
});

it('fails the Pin when Pinterest cannot process the video', function () {
    $channel = $this->pinterestChannel($this->team);
    $video = $this->media->add($this->team, 'video/mp4', 11, 'VIDEO-BYTES');

    Http::fake([
        PIN.'/media' => Http::response(['media_id' => '5', 'upload_url' => 'https://pinterest-media-upload.s3-accelerate.amazonaws.com/', 'upload_parameters' => []], 201),
        'https://pinterest-media-upload.s3-accelerate.amazonaws.com/' => Http::response('', 204),
        PIN.'/media/5' => Http::response(['status' => 'failed']),
    ]);

    $post = $this->dueWithOptions($this->user, $this->team, $channel, 'Watch this', ['board_id' => '901'], ['media' => [['media_id' => $video]]]);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Failed)
        ->and($this->target($post)->error_code)->toBe('media_rejected');
});

/*
| Failures
*/
it('waits when Pinterest limits the account, then pins', function () {
    $channel = $this->pinterestChannel($this->team);
    $image = $this->media->add($this->team);

    Http::fake([PIN.'/pins' => Http::sequence()
        ->push(['code' => 8, 'message' => 'Rate limit exceeded'], 429, ['x-ratelimit-reset' => '45'])
        ->push(['id' => '888'], 201),
    ]);

    $post = $this->dueWithOptions($this->user, $this->team, $channel, 'A pin', ['board_id' => '901'], ['media' => [['media_id' => $image]]]);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying)
        ->and((int) round(now()->diffInSeconds($this->target($post)->due_at)))->toBe(45);

    $this->travel(46)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published);
});

it('refreshes a refused token once, and asks for a reconnect when that fails too', function () {
    $channel = $this->pinterestChannel($this->team);
    $image = $this->media->add($this->team);

    Http::fake([
        PIN.'/pins' => Http::sequence()->push(['code' => 2, 'message' => 'Authentication failed.'], 401)->push(['id' => '889'], 201)->push(['code' => 2, 'message' => 'Authentication failed.'], 401),
        PIN.'/oauth/token' => Http::sequence()
            ->push(['access_token' => 'pin-access-2', 'refresh_token' => 'pin-refresh-2', 'expires_in' => 2592000])
            ->push(['code' => 283, 'message' => 'Refresh token not found.', 'error' => 'invalid_grant'], 400),
    ]);

    $first = $this->dueWithOptions($this->user, $this->team, $channel, 'A pin', ['board_id' => '901'], ['media' => [['media_id' => $image]]]);
    $this->tick();

    expect($this->target($first)->status)->toBe(PostTargetStatus::Published)
        ->and(($this->sent)('/pins')[1]->header('Authorization')[0])->toBe('Bearer pin-access-2');

    $second = $this->dueWithOptions($this->user, $this->team, $channel, 'Another pin', ['board_id' => '901'], ['media' => [['media_id' => $image]]]);
    $this->tick();

    expect($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($this->target($second)->hold_reason)->toBe(HoldReason::ChannelReconnectRequired);
});

it('says the board is gone when Pinterest cannot find it', function () {
    $channel = $this->pinterestChannel($this->team);
    $image = $this->media->add($this->team);

    Http::fake([PIN.'/pins' => Http::response(['code' => 40, 'message' => 'Board not found.'], 404)]);

    $post = $this->dueWithOptions($this->user, $this->team, $channel, 'A pin', ['board_id' => '901'], ['media' => [['media_id' => $image]]]);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Failed)
        ->and($this->target($post)->error_code)->toBe('destination_not_found');
});

/*
| Reconcile and delete
*/
it('does not pin twice after a lost answer', function () {
    $connector = app(PinterestConnector::class);
    $context = $this->contextFor($this->pinterestChannel($this->team));
    $request = new PublishRequest('pt_1', 'The best soup', [new PublishMedia('m', 'https://media.test/m', 'image/jpeg', 100)], ['board_id' => '901', 'title' => 'Soup'], 'pin');
    $step = $connector->plan($request)->steps[0];
    $asked = new Step($step->key, false, [...$step->payload, 'started_at' => now()->subSeconds(30)->toIso8601String()]);
    $pin = fn (string $id, string $board, string $created) => ['id' => $id, 'board_id' => $board, 'title' => 'Soup', 'description' => 'The best soup', 'created_at' => $created];

    Http::fake([PIN.'/pins*' => Http::sequence()
        ->push(['items' => [
            $pin('old', '901', now()->subDay()->toIso8601String()),
            $pin('other-board', '902', now()->toIso8601String()),
            $pin('found', '901', now()->subSeconds(10)->toIso8601String()),
        ], 'bookmark' => null])
        // The whole list was read and the Pin is not in it: safe to create.
        ->push(['items' => [$pin('old', '901', now()->subDay()->toIso8601String())], 'bookmark' => null])
        // More Pins than one page: Pinterest promises no order, so nobody can tell.
        ->push(['items' => [$pin('old', '901', now()->subDay()->toIso8601String())], 'bookmark' => 'more']),
    ]);

    $found = $connector->reconcile($asked, $request, $context, new Checkpoint);

    expect($step->repeatable)->toBeFalse()
        ->and($found->status)->toBe(StepResult::PUBLISHED)
        ->and($found->externalId)->toBe('found')
        ->and($connector->reconcile($asked, $request, $context, new Checkpoint)->status)->toBe(StepResult::ABSENT)
        ->and($connector->reconcile($asked, $request, $context, new Checkpoint))->toBeNull();
});

it('deletes a Pin', function () {
    $context = $this->contextFor($this->pinterestChannel($this->team));

    Http::fake([PIN.'/pins/777' => Http::response('', 204)]);

    app(PinterestConnector::class)->delete('777', $context);

    expect(Http::recorded()->sole()[0]->method())->toBe('DELETE');
});
