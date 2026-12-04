<?php

use App\Connectors\ConnectorApps;
use App\Connectors\LinkedIn\LinkedInConnector;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Enums\ChannelStatus;
use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Models\Connector;
use App\Models\PublishStep;
use App\Posts\PostValidator;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Posts\Support\BuildsPosts;
use Tests\Feature\Posts\Support\SocialChannels;

uses(BuildsPosts::class, SocialChannels::class);

/*
| The real LinkedIn connector, driven by the engine, against `Http::fake`.
*/
beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->fakeMedia();
    Http::preventStrayRequests();
    config(['publishing.jitter' => 0]);

    $this->sent = fn (string $path) => Http::recorded(fn (Request $request) => str_contains($request->url(), $path))->map(fn ($pair) => $pair[0])->values();
    $this->steps = fn ($target) => PublishStep::query()->where('post_target_id', $target->id)->orderBy('seq')->pluck('step_key')->all();
});

const LI = 'https://api.linkedin.com/rest';
const LI_POST = 'urn:li:share:7100000000000000001';

function liCreated(string $urn = LI_POST)
{
    return Http::response('', 201, ['x-restli-id' => $urn]);
}

it('escapes text for LinkedIn: mentions stay plain, hashtags still link, links are left alone', function (string $text, string $expected) {
    expect(LinkedInConnector::littleText($text))->toBe($expected);
})->with([
    'plain' => ['Hello world', 'Hello world'],
    'a mention is not a mention' => ['Thanks @ada (and all)!', 'Thanks \\@ada \\(and all\\)!'],
    'a hashtag' => ['Ship it #launch_day', 'Ship it {hashtag|\\#|launch_day}'],
    'a number sign that is no hashtag' => ['We are #1 and C# rocks', 'We are \\#1 and C\\# rocks'],
    'a URL keeps its fragment and underscores' => ['See https://example.com/a_b#top now', 'See https://example.com/a_b#top now'],
    'markup characters' => ['2 * 3 < 7 | {x} [y] ~z_ \\', '2 \\* 3 \\< 7 \\| \\{x\\} \\[y\\] \\~z\\_ \\\\'],
]);

it('publishes a text post as the member, with the versioned headers', function () {
    $channel = $this->linkedinChannel($this->team);

    Http::fake([LI.'/posts' => liCreated()]);

    $post = $this->dueWithOptions($this->user, $this->team, $channel, 'Hello @LinkedIn #news', ['visibility' => 'CONNECTIONS']);
    $this->tick();

    $target = $this->target($post);
    $sent = ($this->sent)('/rest/posts')->sole();

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->external_id)->toBe(LI_POST)
        ->and($target->external_url)->toBe('https://www.linkedin.com/feed/update/'.LI_POST.'/')
        ->and($sent->data())->toBe([
            'author' => 'urn:li:person:abc123',
            'commentary' => 'Hello \\@LinkedIn {hashtag|\\#|news}',
            'visibility' => 'CONNECTIONS',
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => false,
        ])
        ->and($sent->header('LinkedIn-Version')[0])->toBe(LinkedInConnector::DEFAULT_VERSION)
        ->and($sent->header('X-Restli-Protocol-Version')[0])->toBe('2.0.0')
        ->and($sent->header('Authorization')[0])->toBe('Bearer li-access');
});

it('publishes a link post as a Page, always publicly, with the admin\'s API version', function () {
    $channel = $this->linkedinChannel($this->team, ['external_id' => 'urn:li:organization:5515715', 'kind' => 'page']);
    Connector::query()->where('platform', 'linkedin')->update(['api_version' => '202611']);
    app(ConnectorApps::class)->flush();

    Http::fake([LI.'/posts' => liCreated()]);

    $post = $this->dueWithOptions($this->user, $this->team, $channel, 'Read this', [
        'visibility' => 'CONNECTIONS',
        'link_url' => 'https://zenister.ai/blog/launch',
        'link_title' => 'We launched',
        'link_description' => 'All about it.',
    ]);
    $this->tick();

    $sent = ($this->sent)('/rest/posts')->sole();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($sent['author'])->toBe('urn:li:organization:5515715')
        ->and($sent['visibility'])->toBe('PUBLIC')
        ->and($sent['content'])->toBe(['article' => ['source' => 'https://zenister.ai/blog/launch', 'title' => 'We launched', 'description' => 'All about it.']])
        ->and($sent->header('LinkedIn-Version')[0])->toBe('202611');
});

it('publishes one image: asks for an upload address, PUTs the bytes, posts with the image and its alt text', function () {
    $channel = $this->linkedinChannel($this->team);
    $image = $this->media->add($this->team, 'image/png', 9, 'PNG-BYTES', alt: 'A chart');

    Http::fake([
        LI.'/images?action=initializeUpload' => Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/img-1', 'image' => 'urn:li:image:C4E10AQ1']]),
        'https://www.linkedin.com/dms-uploads/img-1' => Http::response('', 201),
        LI.'/posts' => liCreated(),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'One picture', extra: ['media' => [['media_id' => $image]]]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);
    $put = ($this->sent)('/dms-uploads/img-1')->sole();

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and(($this->steps)($target))->toBe(['media:0:upload', 'create_post'])
        ->and(($this->sent)('/images')->sole()->data())->toBe(['initializeUploadRequest' => ['owner' => 'urn:li:person:abc123']])
        ->and($put->method())->toBe('PUT')
        ->and($put->body())->toBe('PNG-BYTES')
        ->and($put->header('Content-Type')[0])->toBe('image/png')
        ->and(($this->sent)('/rest/posts')->sole()['content'])->toBe(['media' => ['id' => 'urn:li:image:C4E10AQ1', 'altText' => 'A chart']]);
});

it('publishes several images as one multi-image post, in order', function () {
    $channel = $this->linkedinChannel($this->team);
    $first = $this->media->add($this->team, 'image/jpeg', 6, 'JPEG-1');
    $second = $this->media->add($this->team, 'image/jpeg', 6, 'JPEG-2', alt: 'Second');

    Http::fake([
        LI.'/images?action=initializeUpload' => Http::sequence()
            ->push(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/a', 'image' => 'urn:li:image:A']])
            ->push(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/b', 'image' => 'urn:li:image:B']]),
        'https://www.linkedin.com/dms-uploads/*' => Http::response('', 201),
        LI.'/posts' => liCreated(),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Two pictures', extra: ['media' => [['media_id' => $first], ['media_id' => $second]]]);
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and(($this->sent)('/dms-uploads/')->map(fn (Request $request) => $request->body())->all())->toBe(['JPEG-1', 'JPEG-2'])
        ->and(($this->sent)('/rest/posts')->sole()['content'])->toBe(['multiImage' => ['images' => [['id' => 'urn:li:image:A'], ['id' => 'urn:li:image:B', 'altText' => 'Second']]]]);
});

it('uploads a video in the parts LinkedIn asks for, finalizes with their ETags in order, waits, then posts', function () {
    $channel = $this->linkedinChannel($this->team);
    $part = LinkedInConnector::PART_BYTES;
    // Five parts: one batch of four and one of one.
    $bytes = str_repeat('1', $part).str_repeat('2', $part).str_repeat('3', $part).str_repeat('4', $part).'LAST';
    $video = $this->media->add($this->team, 'video/mp4', strlen($bytes), $bytes);
    $instruction = fn (int $index, int $length) => ['uploadUrl' => "https://www.linkedin.com/dms-uploads/vid-1/part-{$index}", 'firstByte' => $index * $part, 'lastByte' => $index * $part + $length - 1];

    Http::fake([
        LI.'/videos?action=initializeUpload' => Http::response(['value' => [
            'video' => 'urn:li:video:D5610AQ1',
            'uploadToken' => 'upload-token-1',
            // Out of order on purpose.
            'uploadInstructions' => [$instruction(4, 4), $instruction(0, $part), $instruction(1, $part), $instruction(2, $part), $instruction(3, $part)],
        ]]),
        'https://www.linkedin.com/dms-uploads/vid-1/part-0' => Http::response('', 200, ['ETag' => 'etag-0']),
        'https://www.linkedin.com/dms-uploads/vid-1/part-1' => Http::response('', 200, ['ETag' => 'etag-1']),
        'https://www.linkedin.com/dms-uploads/vid-1/part-2' => Http::response('', 200, ['ETag' => 'etag-2']),
        'https://www.linkedin.com/dms-uploads/vid-1/part-3' => Http::response('', 200, ['ETag' => 'etag-3']),
        'https://www.linkedin.com/dms-uploads/vid-1/part-4' => Http::response('', 200, ['ETag' => 'etag-4']),
        LI.'/videos?action=finalizeUpload' => Http::response('', 200),
        LI.'/videos/urn%3Ali%3Avideo%3AD5610AQ1' => Http::sequence()->push(['status' => 'PROCESSING'])->push(['status' => 'AVAILABLE']),
        LI.'/posts' => liCreated(),
    ]);

    $post = $this->dueWithOptions($this->user, $this->team, $channel, 'A video', ['media_title' => 'Demo'], ['media' => [['media_id' => $video]]]);
    $this->tick();

    $target = $this->target($post);

    // LinkedIn is still processing: nothing is posted, and no worker is held.
    expect($target->status)->toBe(PostTargetStatus::Processing)
        ->and((int) round(now()->diffInSeconds($target->due_at)))->toBe(15)
        ->and(($this->sent)('/rest/posts'))->toHaveCount(0);

    $this->travel(16)->seconds();
    $this->tick();

    $target = $this->target($post);
    $parts = ($this->sent)('/dms-uploads/vid-1/');

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and(($this->steps)($target))->toBe(['media:0:init', 'media:0:parts:0', 'media:0:parts:1', 'media:0:finalize', 'media:0:ready', 'create_post'])
        ->and(($this->sent)('action=initializeUpload')->sole()['initializeUploadRequest'])->toBe(['owner' => 'urn:li:person:abc123', 'fileSizeBytes' => strlen($bytes), 'uploadCaptions' => false, 'uploadThumbnail' => false])
        // Every part once, in byte order, with exactly its bytes, and without the token: the address is signed.
        ->and($parts->map(fn (Request $request) => substr($request->url(), -6))->all())->toBe(['part-0', 'part-1', 'part-2', 'part-3', 'part-4'])
        ->and($parts[2]->body())->toBe(str_repeat('3', $part))
        ->and($parts[4]->body())->toBe('LAST')
        ->and($parts[0]->header('Content-Type')[0])->toBe('application/octet-stream')
        ->and($parts[0]->hasHeader('Authorization'))->toBeFalse()
        ->and(($this->sent)('action=finalizeUpload')->sole()['finalizeUploadRequest'])->toBe([
            'video' => 'urn:li:video:D5610AQ1',
            'uploadToken' => 'upload-token-1',
            'uploadedPartIds' => ['etag-0', 'etag-1', 'etag-2', 'etag-3', 'etag-4'],
        ])
        ->and(($this->sent)('/rest/videos/urn'))->toHaveCount(2)
        ->and(($this->sent)('/rest/posts')->sole()['content'])->toBe(['media' => ['id' => 'urn:li:video:D5610AQ1', 'title' => 'Demo']]);
});

it('resumes a video at the batch that failed and treats a second finalize as done', function () {
    $channel = $this->linkedinChannel($this->team);
    $bytes = 'TINY-VIDEO';
    $video = $this->media->add($this->team, 'video/mp4', strlen($bytes), $bytes);

    Http::fake([
        LI.'/videos?action=initializeUpload' => Http::response(['value' => ['video' => 'urn:li:video:V2', 'uploadToken' => '', 'uploadInstructions' => [
            ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/vid-2/part-0', 'firstByte' => 0, 'lastByte' => 9],
        ]]]),
        'https://www.linkedin.com/dms-uploads/vid-2/part-0' => Http::sequence()->push('', 503)->push('', 200, ['ETag' => 'etag-0']),
        // The first finalize went through but its answer was lost; the second is refused.
        LI.'/videos?action=finalizeUpload' => Http::sequence()->push('', 504)->push(['message' => 'Upload already finalized'], 400),
        LI.'/videos/urn%3Ali%3Avideo%3AV2' => Http::response(['status' => 'AVAILABLE']),
        LI.'/posts' => liCreated(),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'A video', extra: ['media' => [['media_id' => $video]]]);
    $this->makeDue($post);

    $this->tick();
    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying);

    $this->travel(61)->seconds();
    $this->tick();
    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying);

    $this->travel(301)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and(($this->sent)('action=initializeUpload'))->toHaveCount(1)
        ->and(($this->sent)('/dms-uploads/vid-2/'))->toHaveCount(2)
        ->and(($this->sent)('/rest/posts'))->toHaveCount(1);
});

it('asks for a new video upload when the signed addresses of the first have run out', function () {
    $channel = $this->linkedinChannel($this->team);
    $bytes = 'TINY-VIDEO';
    $video = $this->media->add($this->team, 'video/mp4', strlen($bytes), $bytes);
    $upload = fn (string $name) => ['value' => ['video' => "urn:li:video:{$name}", 'uploadToken' => '', 'uploadInstructions' => [
        ['uploadUrl' => "https://www.linkedin.com/dms-uploads/{$name}/part-0", 'firstByte' => 0, 'lastByte' => 9],
    ]]];

    Http::fake([
        LI.'/videos?action=initializeUpload' => Http::sequence()->push($upload('OLD'))->push($upload('NEW')),
        'https://www.linkedin.com/dms-uploads/OLD/part-0' => Http::response('', 403),
        'https://www.linkedin.com/dms-uploads/NEW/part-0' => Http::response('', 200, ['ETag' => 'etag-new']),
        LI.'/videos?action=finalizeUpload' => Http::response('', 200),
        LI.'/videos/urn%3Ali%3Avideo%3ANEW' => Http::response(['status' => 'AVAILABLE']),
        LI.'/posts' => liCreated(),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'A video', extra: ['media' => [['media_id' => $video]]]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Retrying)
        ->and($target->attempts)->toBe(0)
        ->and($target->error_detail['restart_from'])->toBe('media:0:init')
        ->and(($this->steps)($target))->toBe([]);

    $this->travel(6)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and(($this->sent)('action=initializeUpload'))->toHaveCount(2)
        ->and(($this->sent)('/dms-uploads/OLD/'))->toHaveCount(1)
        ->and(($this->sent)('action=finalizeUpload')->sole()['finalizeUploadRequest'])->toBe(['video' => 'urn:li:video:NEW', 'uploadToken' => '', 'uploadedPartIds' => ['etag-new']])
        ->and(($this->sent)('/rest/posts')->sole()['content']['media']['id'])->toBe('urn:li:video:NEW');
});

it('publishes a document once LinkedIn has processed it, and fails when processing fails', function () {
    $channel = $this->linkedinChannel($this->team);
    $pdf = $this->media->add($this->team, 'application/pdf', 9, '%PDF-1.7 ');

    Http::fake([
        LI.'/documents?action=initializeUpload' => Http::sequence()
            ->push(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/doc-1', 'document' => 'urn:li:document:D1']])
            ->push(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/doc-2', 'document' => 'urn:li:document:D2']]),
        'https://www.linkedin.com/dms-uploads/*' => Http::response('', 201),
        LI.'/documents/urn%3Ali%3Adocument%3AD1' => Http::response(['status' => 'AVAILABLE']),
        LI.'/documents/urn%3Ali%3Adocument%3AD2' => Http::response(['status' => 'PROCESSING_FAILED']),
        LI.'/posts' => liCreated(),
    ]);

    $good = $this->scheduled($this->user, $this->team, [$channel], text: 'Our deck', extra: ['media' => [['media_id' => $pdf]]]);
    $this->makeDue($good);
    $this->tick();

    expect($this->target($good)->status)->toBe(PostTargetStatus::Published)
        ->and(($this->steps)($this->target($good)))->toBe(['media:0:upload', 'media:0:ready', 'create_post'])
        ->and(($this->sent)('/dms-uploads/doc-1')->sole()->body())->toBe('%PDF-1.7 ')
        // A document needs a title; there is a default.
        ->and(($this->sent)('/rest/posts')->sole()['content'])->toBe(['media' => ['id' => 'urn:li:document:D1', 'title' => 'Document']]);

    $bad = $this->scheduled($this->user, $this->team, [$channel], text: 'Another deck', extra: ['media' => [['media_id' => $pdf]]]);
    $this->makeDue($bad);
    $this->tick();

    expect($this->target($bad)->status)->toBe(PostTargetStatus::Failed)
        ->and($this->target($bad)->error_code)->toBe('media_rejected')
        ->and(($this->sent)('/rest/posts'))->toHaveCount(1);
});

it('refuses what LinkedIn cannot take before anything is scheduled', function (array $media, array $options, string $text, string $reason) {
    $files = array_map(fn (array $file) => new PublishMedia('m', 'https://media.test/m', ...$file), $media);

    expect(fn () => app(LinkedInConnector::class)->plan(new PublishRequest('pt_1', $text, $files, $options)))
        ->toThrow(fn (ConnectorException $e) => expect($e->reason)->toBe($reason));
})->with([
    'nothing to post' => [[], [], '', 'text_required'],
    'a link card with media' => [[['image/jpeg', 100]], ['link_url' => 'https://example.com'], 'Hi', 'option_invalid'],
    'a link that is no address' => [[], ['link_url' => 'example dot com'], 'Hi', 'option_invalid'],
    'an unknown visibility' => [[], ['visibility' => 'FRIENDS'], 'Hi', 'option_invalid'],
    'a video with an image' => [[['video/mp4', 100], ['image/jpeg', 100]], [], 'Hi', 'media_mix_not_supported'],
    'two documents' => [[['application/pdf', 100], ['application/pdf', 100]], [], 'Hi', 'media_mix_not_supported'],
    'a MOV video' => [[['video/quicktime', 100]], [], 'Hi', 'media_type_not_supported'],
    'a WebP image' => [[['image/webp', 100]], [], 'Hi', 'media_type_not_supported'],
    'a video over 500 MB' => [[['video/mp4', 501 * 1048576]], [], 'Hi', 'media_too_large'],
    'a video of unknown size' => [[['video/mp4', null]], [], 'Hi', 'media_not_ready'],
    'a document over 100 MB' => [[['application/pdf', 101 * 1048576]], [], 'Hi', 'media_too_large'],
]);

it('tells the composer about the limits: 3000 characters, 20 images, no threads', function () {
    $channel = $this->linkedinChannel($this->team);
    $report = app(PostValidator::class)->validate($this->draft($this->user, $this->team, [$channel], str_repeat('a', 3001), ['chain' => [['text' => 'More']]]))->toArray();

    expect(collect($report['issues'])->pluck('code')->all())->toBe(['text_too_long', 'thread_not_supported'])
        ->and($report['channels'][0]['limits'])->toMatchArray(['text_max' => 3000, 'count_by' => 'chars', 'media_max' => 20, 'thread' => false]);
});

/*
| Failures
*/
it('holds the post and asks for a reconnect when the 60 day token has run out', function () {
    $channel = $this->linkedinChannel($this->team, tokens: new TokenSet(accessToken: 'li-access', expiresAt: CarbonImmutable::now()->subMinute()));

    $post = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($post);
    $this->tick();

    expect($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($channel->fresh()->status_reason)->toBe('token_expired')
        ->and($this->target($post)->status)->toBe(PostTargetStatus::Scheduled)
        ->and($this->target($post)->hold_reason)->toBe(HoldReason::ChannelReconnectRequired);

    Http::assertNothingSent();
});

it('asks for a reconnect when LinkedIn says the token was revoked', function () {
    $channel = $this->linkedinChannel($this->team);

    Http::fake([LI.'/posts' => Http::response(['status' => 401, 'serviceErrorCode' => 65601, 'code' => 'REVOKED_ACCESS_TOKEN', 'message' => 'The token used in the request has been revoked by the user'], 401)]);

    $post = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($post);
    $this->tick();

    expect($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($this->target($post)->hold_reason)->toBe(HoldReason::ChannelReconnectRequired);
});

it('waits when LinkedIn limits the app, and says so when the content is a duplicate', function () {
    $channel = $this->linkedinChannel($this->team);

    Http::fake([LI.'/posts' => Http::sequence()
        ->push(['status' => 429, 'message' => 'Resource level throttle APPLICATION_AND_MEMBER DAY limit reached'], 429, ['Retry-After' => '120'])
        ->push(['status' => 422, 'message' => 'Content is a duplicate of urn:li:share:7000000000000000000'], 422),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Retrying)
        ->and($target->error_code)->toBe('platform_rate_limited')
        ->and((int) round(now()->diffInSeconds($target->due_at)))->toBe(120);

    $this->travel(121)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Failed)
        ->and($this->target($post)->error_code)->toBe('duplicate_content');
});

/*
| Reconcile and delete
*/
it('does not post twice after a lost answer: it finds the post, or cannot tell, but never guesses', function () {
    $connector = app(LinkedInConnector::class);
    $context = $this->contextFor($this->linkedinChannel($this->team));
    $request = new PublishRequest('pt_1', 'Big news #today');
    $step = $connector->plan($request)->steps[0];
    $asked = new Step($step->key, false, [...$step->payload, 'started_at' => now()->subSeconds(30)->toIso8601String()]);

    Http::fake([LI.'/posts*' => Http::sequence()
        ->push(['elements' => [
            ['id' => 'urn:li:share:OLD', 'commentary' => 'Big news {hashtag|\\#|today}', 'createdAt' => now()->subDay()->getTimestampMs()],
            ['id' => 'urn:li:share:FOUND', 'commentary' => 'Big news {hashtag|\\#|today}', 'createdAt' => now()->subSeconds(20)->getTimestampMs()],
        ]])
        ->push(['elements' => []])
        // Reading posts needs a permission most apps do not have.
        ->push(['status' => 403, 'code' => 'ACCESS_DENIED', 'message' => 'Not enough permissions to access: posts.FINDER-author'], 403),
    ]);

    $found = $connector->reconcile($asked, $request, $context, new Checkpoint);

    expect($step->repeatable)->toBeFalse()
        ->and($found->status)->toBe(StepResult::PUBLISHED)
        ->and($found->externalId)->toBe('urn:li:share:FOUND')
        ->and($connector->reconcile($asked, $request, $context, new Checkpoint)->status)->toBe(StepResult::ABSENT)
        ->and($connector->reconcile($asked, $request, $context, new Checkpoint))->toBeNull();

    $query = ($this->sent)('/rest/posts')[0];

    expect($query['q'])->toBe('author')->and($query['author'])->toBe('urn:li:person:abc123');
});

it('fails the post for a person to check when the answer was lost and LinkedIn will not show the posts', function () {
    $channel = $this->linkedinChannel($this->team);

    Http::fake([
        LI.'/posts' => Http::response('', 502),
        LI.'/posts?*' => Http::response(['status' => 403, 'message' => 'Not enough permissions'], 403),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel]);
    $this->makeDue($post);
    $this->tick();
    $this->travel(61)->seconds();
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Failed)
        ->and($target->error_detail['unknown_outcome'] ?? null)->toBeTrue()
        ->and(($this->sent)('/rest/posts')->filter(fn (Request $request) => $request->method() === 'POST'))->toHaveCount(1);
});

it('deletes a post by its URN', function () {
    $context = $this->contextFor($this->linkedinChannel($this->team));

    Http::fake([LI.'/posts/*' => Http::response('', 204)]);

    app(LinkedInConnector::class)->delete(LI_POST, $context);

    $sent = Http::recorded()->sole()[0];

    expect($sent->method())->toBe('DELETE')->and($sent->url())->toBe(LI.'/posts/urn%3Ali%3Ashare%3A7100000000000000001');
});
