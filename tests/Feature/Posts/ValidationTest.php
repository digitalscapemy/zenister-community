<?php

use App\Actions\Posts\SavePost;
use App\Actions\Posts\SchedulePost;
use App\Enums\ChannelStatus;
use App\Enums\PostStatus;
use App\Exceptions\Posts\PostValidationFailed;
use App\Posts\PostValidator;
use App\Posts\ValidationReport;
use App\Support\SafeHttp;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Posts\Support\BuildsPosts;
use Tests\Feature\Posts\Support\RealChannels;

uses(BuildsPosts::class, RealChannels::class);

beforeEach(function () {
    [$this->user, $this->team] = $this->workspace();
    $this->fakeMedia();
    Http::preventStrayRequests();

    /** The issues of one channel, as [code => issue]. */
    $this->issues = function ($post, $channel = null) {
        $report = app(PostValidator::class)->validate($post->fresh());
        $issues = collect($report->issues())->when($channel !== null, fn ($all) => $all->where('channel_id', $channel->id));

        return $issues->keyBy('code')->all();
    };
});

afterEach(fn () => SafeHttp::resolveUsing(null));

it('reports nothing for a post that fits every channel', function () {
    $post = $this->draft($this->user, $this->team, [$this->blueskyChannel($this->team), $this->mastodonChannel($this->team), $this->telegramChannel($this->team)]);

    $report = app(PostValidator::class)->validate($post);

    expect($report->valid())->toBeTrue()->and($report->issues())->toBe([])->and($report->toArray()['channels'])->toHaveCount(3);
});

it('checks the text against each channel on its own terms and never cuts it', function () {
    $bluesky = $this->blueskyChannel($this->team);
    $mastodon = $this->mastodonChannel($this->team, 1000);
    $telegram = $this->telegramChannel($this->team);

    // 400 characters: too long for Bluesky (300), fine for this Mastodon server (1000) and Telegram (4096).
    $text = str_repeat('a', 400);
    $post = $this->draft($this->user, $this->team, [$bluesky, $mastodon, $telegram], $text);

    $report = app(PostValidator::class)->validate($post);
    $error = $report->errors()[0];

    expect($report->valid())->toBeFalse()
        ->and($report->errors())->toHaveCount(1)
        ->and($error)->toMatchArray([
            'target_id' => $this->target($post, $bluesky)->id,
            'channel_id' => $bluesky->id,
            'severity' => 'error',
            'code' => 'text_too_long',
            'field' => 'text',
            'limit' => 300,
            'actual' => 400,
        ])
        ->and($post->fresh()->body)->toBe($text);
});

it('counts Bluesky text in graphemes and uses the Mastodon server\'s own limit', function () {
    $bluesky = $this->blueskyChannel($this->team);
    $mastodon = $this->mastodonChannel($this->team, 500);

    // 300 family emoji: 300 graphemes, far more than 500 characters.
    $post = $this->draft($this->user, $this->team, [$bluesky, $mastodon], str_repeat('👩‍👩‍👧', 300));

    expect(($this->issues)($post, $bluesky))->toBe([])
        ->and(($this->issues)($post, $mastodon))->toHaveKey('text_too_long')
        ->and(($this->issues)($post, $mastodon)['text_too_long']['limit'])->toBe(500);
});

it('lists each channel with its limits', function () {
    $bluesky = $this->blueskyChannel($this->team);
    $mastodon = $this->mastodonChannel($this->team, 1000);
    $wordpress = $this->wordpressChannel($this->team);

    $post = $this->draft($this->user, $this->team, [$bluesky, $mastodon, $wordpress], 'Hello');
    $channels = collect(app(PostValidator::class)->validate($post)->toArray()['channels'])->keyBy('platform');

    expect($channels['bluesky']['limits'])->toBe(['text_max' => 300, 'count_by' => 'graphemes', 'text_required' => true, 'media_min' => 0, 'media_max' => 4, 'thread' => true, 'thread_max_parts' => 25])
        ->and($channels['mastodon']['limits']['text_max'])->toBe(1000)
        ->and($channels['mastodon']['limits']['count_by'])->toBe('chars')
        ->and($channels['mastodon']['limits']['thread'])->toBeTrue()
        ->and($channels['wordpress']['post_type'])->toBe('article')
        ->and($channels['wordpress']['limits']['text_max'])->toBeNull()
        ->and($channels['wordpress']['limits']['thread'])->toBeFalse()
        ->and($channels['bluesky']['text_length'])->toBe(5)
        ->and($channels['bluesky']['publishable'])->toBeTrue()
        ->and($channels['bluesky']['issues'])->toBe([]);
});

it('requires text where the platform does', function () {
    $telegram = $this->telegramChannel($this->team);
    $post = $this->draft($this->user, $this->team, [$telegram], '');

    expect(($this->issues)($post))->toHaveKey('text_required');
});

it('fails media a connector cannot publish, when scheduling and not when publishing', function () {
    $telegram = $this->telegramChannel($this->team);
    $bluesky = $this->blueskyChannel($this->team);
    // Telegram takes photos whose width and height add up to 10,000 pixels at most.
    $image = $this->media->add($this->team, width: 9000, height: 2000);

    $post = $this->draft($this->user, $this->team, [$telegram, $bluesky], 'With a picture', ['media' => [['media_id' => $image]]]);

    expect(($this->issues)($post, $bluesky))->toBe([])
        ->and(($this->issues)($post, $telegram))->toHaveKey('media_dimensions')
        ->and(($this->issues)($post, $telegram)['media_dimensions']['message'])->toContain('too large for Telegram')
        ->and(($this->issues)($post, $telegram)['media_dimensions']['field'])->toBe('media');

    try {
        app(SchedulePost::class)->handle($this->user, $post, now()->addDay()->toIso8601String());
        $this->fail('Scheduling should have been refused.');
    } catch (PostValidationFailed $e) {
        expect($e->report->errors())->toHaveCount(1)->and($e->report->errors()[0]['channel_id'])->toBe($telegram->id);
    }

    expect($post->fresh()->status)->toBe(PostStatus::Draft);

    // The same post for Bluesky alone can be scheduled.
    $post = app(SavePost::class)->handle($this->user, $this->team, ['targets' => [['channel_id' => $bluesky->id]]], $post->fresh());

    expect(app(SchedulePost::class)->handle($this->user, $post, now()->addDay()->toIso8601String())->status)->toBe(PostStatus::Scheduled);
});

it('fails what the connector says it cannot publish yet: video, oversized and unsupported images', function (string $mime, int $size, string $platform, string $code) {
    $channel = $platform === 'bluesky' ? $this->blueskyChannel($this->team) : $this->mastodonChannel($this->team);
    $file = $this->media->add($this->team, $mime, $size);

    $post = $this->draft($this->user, $this->team, [$channel], 'Look', ['media' => [['media_id' => $file]]]);
    $issues = ($this->issues)($post);

    expect($issues)->toHaveKey($code)->and($issues[$code]['severity'])->toBe('error')->and($issues[$code]['field'])->toBe('media');
})->with([
    'Bluesky video' => ['video/mp4', 5_000_000, 'bluesky', 'media_type_not_supported'],
    'Bluesky image over 1 MB' => ['image/jpeg', 1_000_001, 'bluesky', 'media_too_large'],
    'Bluesky GIF' => ['image/gif', 2048, 'bluesky', 'media_type_not_supported'],
    'Mastodon video' => ['video/mp4', 5_000_000, 'mastodon', 'media_type_not_supported'],
    'Mastodon image over 16 MB' => ['image/png', 17 * 1024 * 1024, 'mastodon', 'media_too_large'],
]);

it('allows at most four images on Bluesky and Mastodon', function () {
    $bluesky = $this->blueskyChannel($this->team);
    $files = array_map(fn () => ['media_id' => $this->media->add($this->team)], range(1, 5));

    $post = $this->draft($this->user, $this->team, [$bluesky], 'Five', ['media' => $files]);
    $issue = ($this->issues)($post)['too_many_media'];

    expect($issue['limit'])->toBe(4)->and($issue['actual'])->toBe(5);
});

it('reports media that is gone or still processing', function () {
    $bluesky = $this->blueskyChannel($this->team);
    $gone = $this->media->add($this->team);
    $processing = $this->media->add($this->team, ready: false);

    $post = $this->draft($this->user, $this->team, [$bluesky], 'Two files', ['media' => [['media_id' => $gone], ['media_id' => $processing]]]);
    $this->media->remove($gone);

    $issues = collect(app(PostValidator::class)->validate($post->fresh())->issues())->keyBy('field');

    expect($issues['media.0']['code'])->toBe('media_not_found')->and($issues['media.1']['code'])->toBe('media_not_ready');
});

it('validates a channel\'s own caption and media instead of the post\'s', function () {
    $bluesky = $this->blueskyChannel($this->team);
    $mastodon = $this->mastodonChannel($this->team);

    $post = app(SavePost::class)->handle($this->user, $this->team, [
        'text' => str_repeat('a', 450),
        'targets' => [
            ['channel_id' => $bluesky->id, 'text' => 'Short for Bluesky'],
            ['channel_id' => $mastodon->id],
        ],
    ]);

    $report = app(PostValidator::class)->validate($post);
    $channels = collect($report->toArray()['channels'])->keyBy('platform');

    expect($report->valid())->toBeTrue()
        ->and($channels['bluesky']['text_length'])->toBe(17)
        ->and($channels['mastodon']['text_length'])->toBe(450);
});

it('checks every part of a thread, and refuses a thread on a platform without threads', function () {
    $bluesky = $this->blueskyChannel($this->team);
    $telegram = $this->telegramChannel($this->team);

    $post = $this->draft($this->user, $this->team, [$bluesky, $telegram], 'One', [
        'chain' => [['text' => 'Two'], ['text' => str_repeat('b', 301)], ['text' => '']],
    ]);

    $bskyIssues = collect(app(PostValidator::class)->validate($post)->issues())->where('channel_id', $bluesky->id)->keyBy('field');

    expect($bskyIssues->keys()->all())->toBe(['chain.1.text', 'chain.2.text'])
        ->and($bskyIssues['chain.1.text']['code'])->toBe('text_too_long')
        ->and($bskyIssues['chain.1.text']['actual'])->toBe(301)
        ->and($bskyIssues['chain.2.text']['code'])->toBe('text_required')
        ->and(($this->issues)($post, $telegram))->toHaveKey('thread_not_supported')
        ->and(($this->issues)($post, $telegram)['thread_not_supported']['field'])->toBe('chain');
});

it('blocks a channel that needs a reconnect and only warns about a paused one', function () {
    $bluesky = $this->blueskyChannel($this->team);
    $mastodon = $this->mastodonChannel($this->team);

    $post = $this->draft($this->user, $this->team, [$bluesky, $mastodon]);

    $bluesky->forceFill(['status' => ChannelStatus::ReconnectRequired])->save();
    $mastodon->forceFill(['status' => ChannelStatus::Paused])->save();

    $report = app(PostValidator::class)->validate($post->fresh());
    $issues = collect($report->issues())->keyBy('code');

    expect($issues['channel_reconnect_required']['severity'])->toBe(ValidationReport::ERROR)
        ->and($issues['channel_reconnect_required']['field'])->toBe('channel')
        ->and($issues['channel_paused']['severity'])->toBe(ValidationReport::WARNING)
        ->and($report->errors())->toHaveCount(1)
        ->and(collect($report->toArray()['channels'])->keyBy('platform')['bluesky']['publishable'])->toBeFalse();
});

it('blocks a channel whose platform has publishing switched off, and a disconnected one', function () {
    $bluesky = $this->blueskyChannel($this->team);
    $mastodon = $this->mastodonChannel($this->team);
    $post = $this->draft($this->user, $this->team, [$bluesky, $mastodon]);

    $this->enableConnector('bluesky', [], ['publish_enabled' => false]);
    $mastodon->forceFill(['status' => ChannelStatus::Disconnected, 'disconnected_at' => now()])->saveQuietly();

    expect(($this->issues)($post, $bluesky))->toHaveKey('connector_disabled')
        ->and(($this->issues)($post, $mastodon))->toHaveKey('channel_disconnected');
});

it('says a post without channels cannot go out', function () {
    $post = app(SavePost::class)->handle($this->user, $this->team, ['text' => 'Alone']);

    $report = app(PostValidator::class)->validate($post);

    expect($report->valid())->toBeFalse()
        ->and($report->issues()[0])->toMatchArray(['code' => 'targets_required', 'target_id' => null, 'channel_id' => null, 'field' => 'targets'])
        ->and($report->summary())->toBe('Pick at least one channel.');
});
