<?php

use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Tumblr\TumblrConnector;
use App\Enums\ChannelStatus;
use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Posts\PostValidator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Posts\Support\BuildsPosts;
use Tests\Feature\Posts\Support\SocialChannels;

uses(BuildsPosts::class, SocialChannels::class);

/*
| The real Tumblr connector, driven by the engine, against `Http::fake`.
*/
beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->fakeMedia();
    Http::preventStrayRequests();
    config(['publishing.jitter' => 0]);

    $this->sent = fn (string $path) => Http::recorded(fn (Request $request) => str_contains($request->url(), $path))->map(fn ($pair) => $pair[0])->values();
    $this->part = fn (Request $request, string $name) => collect($request->data())->firstWhere('name', $name);
});

const TUMBLR_POSTS = 'https://api.tumblr.com/v2/blog/adawrites/posts';

it('publishes a text post: a heading, one block per paragraph, a link card, tags and a source', function () {
    $channel = $this->tumblrChannel($this->team);

    Http::fake([TUMBLR_POSTS => Http::response(['meta' => ['status' => 201, 'msg' => 'Created'], 'response' => ['id' => '728000000000000001']], 201)]);

    $post = $this->dueWithOptions($this->user, $this->team, $channel, "First paragraph.\n\nSecond one,\nwith a line break.", [
        'title' => 'On engines',
        'tags' => ['engines', '#history', ' '],
        'link_url' => 'https://zenister.ai/blog',
        'link_title' => 'The blog',
        'source_url' => 'https://example.com/source',
    ]);
    $this->tick();

    $target = $this->target($post);
    $sent = ($this->sent)('/posts')->sole();

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->external_id)->toBe('728000000000000001')
        ->and($target->external_url)->toBe('https://www.tumblr.com/adawrites/728000000000000001')
        ->and($sent->isJson())->toBeTrue()
        ->and($sent->data())->toBe([
            'content' => [
                ['type' => 'text', 'subtype' => 'heading1', 'text' => 'On engines'],
                ['type' => 'text', 'text' => 'First paragraph.'],
                ['type' => 'text', 'text' => "Second one,\nwith a line break."],
                ['type' => 'link', 'url' => 'https://zenister.ai/blog', 'title' => 'The blog'],
            ],
            'state' => 'published',
            'tags' => 'engines,history',
            'source_url' => 'https://example.com/source',
        ])
        ->and($sent->header('Authorization')[0])->toBe('Bearer tu-access');
});

it('publishes photos: the files travel with the post, each under the identifier its block names', function () {
    $channel = $this->tumblrChannel($this->team);
    $first = $this->media->add($this->team, 'image/jpeg', 6, 'JPEG-1', alt: 'A gear', width: 800, height: 600);
    $second = $this->media->add($this->team, 'image/png', 5, 'PNG-2', width: null, height: null);

    Http::fake([TUMBLR_POSTS => Http::response(['response' => ['id' => '728000000000000002']], 201)]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Two photos', extra: ['media' => [['media_id' => $first], ['media_id' => $second]]]);
    $this->makeDue($post);
    $this->tick();

    $sent = ($this->sent)('/posts')->sole();
    $json = ($this->part)($sent, 'json');

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($sent->isMultipart())->toBeTrue()
        ->and(collect($sent->data())->pluck('name')->all())->toBe(['json', 'media0', 'media1'])
        ->and($json['headers']['Content-Type'])->toBe('application/json')
        ->and(json_decode($json['contents'], true))->toBe([
            'content' => [
                ['type' => 'image', 'media' => [['type' => 'image/jpeg', 'identifier' => 'media0', 'width' => 800, 'height' => 600]], 'alt_text' => 'A gear'],
                ['type' => 'image', 'media' => [['type' => 'image/png', 'identifier' => 'media1']]],
                ['type' => 'text', 'text' => 'Two photos'],
            ],
            'state' => 'published',
        ])
        ->and((string) ($this->part)($sent, 'media0')['contents'])->toBe('JPEG-1')
        ->and(($this->part)($sent, 'media0')['headers']['Content-Type'])->toBe('image/jpeg')
        ->and((string) ($this->part)($sent, 'media1')['contents'])->toBe('PNG-2');
});

it('publishes a video as a single media object', function () {
    $channel = $this->tumblrChannel($this->team);
    $video = $this->media->add($this->team, 'video/mp4', 11, 'VIDEO-BYTES', width: 1920, height: 1080);

    Http::fake([TUMBLR_POSTS => Http::response(['response' => ['id' => '728000000000000003', 'state' => 'transcoding', 'display_text' => 'Posted to adawrites']], 201)]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: '', extra: ['media' => [['media_id' => $video]]]);
    $this->makeDue($post);
    $this->tick();

    $sent = ($this->sent)('/posts')->sole();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and(json_decode(($this->part)($sent, 'json')['contents'], true)['content'])->toBe([
            ['type' => 'video', 'media' => ['type' => 'video/mp4', 'identifier' => 'media0', 'width' => 1920, 'height' => 1080]],
        ])
        ->and((string) ($this->part)($sent, 'media0')['contents'])->toBe('VIDEO-BYTES');
});

it('refuses what Tumblr cannot take while planning', function (array $media, array $options, string $text, string $reason) {
    $files = array_map(fn (array $file) => new PublishMedia('m', 'https://media.test/m', ...$file), $media);

    expect(fn () => app(TumblrConnector::class)->plan(new PublishRequest('pt_1', $text, $files, $options, 'post')))
        ->toThrow(fn (ConnectorException $e) => expect($e->reason)->toBe($reason));
})->with([
    'nothing to post' => [[], [], ' ', 'text_required'],
    'two videos' => [[['video/mp4', 100], ['video/mp4', 100]], [], 'Hi', 'too_many_media'],
    'a video over 500 MB' => [[['video/mp4', 501 * 1048576]], [], 'Hi', 'media_too_large'],
    'an image over 10 MB' => [[['image/jpeg', 11 * 1048576]], [], 'Hi', 'media_too_large'],
    'a PDF' => [[['application/pdf', 100]], [], 'Hi', 'media_type_not_supported'],
    'more than 30 tags' => [[], ['tags' => array_map(fn (int $n) => "tag{$n}", range(1, 31))], 'Hi', 'option_invalid'],
    'a tag that is too long' => [[], ['tags' => [str_repeat('t', 141)]], 'Hi', 'option_invalid'],
    'a source that is no address' => [[], ['source_url' => 'somewhere'], 'Hi', 'option_invalid'],
]);

it('tells the composer about the limits: 4096 characters, 30 images, no threads', function () {
    $channel = $this->tumblrChannel($this->team);
    $report = app(PostValidator::class)->validate($this->draft($this->user, $this->team, [$channel], str_repeat('a', 4097)))->toArray();

    expect(collect($report['issues'])->pluck('code')->all())->toBe(['text_too_long'])
        ->and($report['channels'][0]['post_type'])->toBe('post')
        ->and($report['channels'][0]['limits'])->toMatchArray(['text_max' => 4096, 'media_max' => 30, 'thread' => false]);
});

/*
| Failures
*/
it('waits for the reset Tumblr gives, and for the next day when the account\'s daily limit is used up', function () {
    $channel = $this->tumblrChannel($this->team);

    Http::fake([TUMBLR_POSTS => Http::sequence()
        ->push(['meta' => ['status' => 429, 'msg' => 'Limit Exceeded']], 429, ['X-Ratelimit-Perhour-Remaining' => '0', 'X-Ratelimit-Perhour-Reset' => '900', 'X-Ratelimit-Perday-Remaining' => '4000', 'X-Ratelimit-Perday-Reset' => '50000'])
        ->push(['meta' => ['status' => 403, 'msg' => 'Forbidden'], 'errors' => [['title' => 'Forbidden', 'code' => 8023, 'detail' => 'You have reached your daily post limit.']]], 403),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying)
        ->and((int) round(now()->diffInSeconds($this->target($post)->due_at)))->toBe(900);

    $this->travel(901)->seconds();
    $this->tick();

    // The daily limit is not a failure of the post: it waits.
    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying)
        ->and($this->target($post)->error_code)->toBe('platform_rate_limited')
        ->and((int) round(now()->diffInSeconds($this->target($post)->due_at)))->toBe(3600);
});

it('refreshes an expired token before posting, and asks for a reconnect when Tumblr refuses the refresh', function () {
    $channel = $this->tumblrChannel($this->team);

    Http::fake([
        TUMBLR_POSTS => Http::response(['response' => ['id' => '728000000000000004']], 201),
        'https://api.tumblr.com/v2/oauth2/token' => Http::sequence()
            ->push(['access_token' => 'tu-access-2', 'refresh_token' => 'tu-refresh-2', 'expires_in' => 2520])
            ->push(['error' => 'invalid_grant', 'error_description' => 'Invalid refresh token'], 400),
    ]);

    $this->travel(41)->minutes();

    $first = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($first);
    $this->tick();

    expect($this->target($first)->status)->toBe(PostTargetStatus::Published)
        ->and(($this->sent)('/posts')->sole()->header('Authorization')[0])->toBe('Bearer tu-access-2')
        // Tumblr rotates refresh tokens: the new one is kept.
        ->and($this->contextFor($channel)->tokens->refreshToken)->toBe('tu-refresh-2');

    $this->travel(43)->minutes();

    $second = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($second);
    $this->tick();

    expect($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($this->target($second)->hold_reason)->toBe(HoldReason::ChannelReconnectRequired)
        ->and(($this->sent)('/posts'))->toHaveCount(1);
});

/*
| Reconcile and delete
*/
it('does not post twice after a lost answer', function () {
    $channel = $this->tumblrChannel($this->team);

    Http::fake([
        TUMBLR_POSTS => Http::response('', 504),   // the answer was lost; Tumblr did create the post
        TUMBLR_POSTS.'?*' => Http::response(['response' => ['posts' => [
            ['id_string' => '9002', 'timestamp' => now()->getTimestamp(), 'content' => [['type' => 'text', 'text' => 'Something else']]],
            ['id_string' => '9001', 'timestamp' => now()->getTimestamp(), 'content' => [['type' => 'text', 'text' => 'Did this go out?']]],
            ['id_string' => '8000', 'timestamp' => now()->subDay()->getTimestamp(), 'content' => [['type' => 'text', 'text' => 'Did this go out?']]],
        ]]]),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Did this go out?');
    $this->makeDue($post);
    $this->tick();
    $this->travel(61)->seconds();
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->external_id)->toBe('9001')
        ->and(Http::recorded(fn (Request $request) => $request->method() === 'POST'))->toHaveCount(1);
});

it('knows a text post is not there, but cannot tell for a video Tumblr may still be converting', function () {
    $connector = app(TumblrConnector::class);
    $context = $this->contextFor($this->tumblrChannel($this->team));
    $asked = fn (PublishRequest $request) => new Step('create_post', false, ['started_at' => now()->subSeconds(30)->toIso8601String()]);
    $text = new PublishRequest('pt_1', 'Never posted', postType: 'post');
    $video = new PublishRequest('pt_2', 'Never posted', [new PublishMedia('m', 'https://media.test/m', 'video/mp4', 100)], postType: 'post');

    Http::fake([TUMBLR_POSTS.'?*' => Http::response(['response' => ['posts' => []]])]);

    expect($connector->plan($text)->steps[0]->repeatable)->toBeFalse()
        ->and($connector->reconcile($asked($text), $text, $context, new Checkpoint)->status)->toBe(StepResult::ABSENT)
        ->and($connector->reconcile($asked($video), $video, $context, new Checkpoint))->toBeNull();
});

it('deletes a post', function () {
    $context = $this->contextFor($this->tumblrChannel($this->team));

    Http::fake(['https://api.tumblr.com/v2/blog/adawrites/post/delete' => Http::response(['meta' => ['status' => 200]])]);

    app(TumblrConnector::class)->delete('728000000000000001', $context);

    expect(Http::recorded()->sole()[0]->data())->toBe(['id' => '728000000000000001']);
});
