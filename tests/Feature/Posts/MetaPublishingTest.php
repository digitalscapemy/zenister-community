<?php

use App\Actions\Channels\CheckChannelHealth;
use App\Actions\Posts\SchedulePost;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Facebook\FacebookConnector;
use App\Connectors\Instagram\InstagramConnector;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Connectors\Threads\ThreadsConnector;
use App\Enums\ChannelStatus;
use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Models\Channel;
use App\Models\PublishStep;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

/*
| The real Facebook, Instagram and Threads connectors, driven by the
| engine, against `Http::fake`. No request ever leaves the test.
*/
const FB = 'https://graph.facebook.com/v27.0';
const IG = 'https://graph.instagram.com/v27.0';
const TH = 'https://graph.threads.net/v1.0';

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->fakeMedia();
    Http::preventStrayRequests();
    config(['publishing.jitter' => 0]);

    $this->sent = fn (string $path, ?string $method = null) => Http::recorded(fn (Request $request) => str_contains($request->url(), $path)
        && ($method === null || $request->method() === $method))->map(fn ($pair) => $pair[0])->values();

    $this->steps = fn ($post) => PublishStep::query()->where('post_target_id', $this->target($post)->id)->orderBy('seq')->pluck('step_key')->all();

    $this->facebook = function (): Channel {
        $this->enableConnector('facebook', ['app_id' => 'fb-id', 'app_secret' => 'fb-secret-0123456789']);

        return $this->channelWithTokens($this->team, 'facebook', new TokenSet('page-token-111'), ['external_id' => '111', 'kind' => 'page', 'name' => 'Corner Bakery']);
    };

    $this->instagram = function (): Channel {
        $this->enableConnector('instagram', ['app_id' => 'ig-id', 'app_secret' => 'ig-secret-0123456789']);

        return $this->channelWithTokens($this->team, 'instagram', new TokenSet('ig-token', expiresAt: CarbonImmutable::now()->addDays(50), refreshable: true), [
            'external_id' => '17841400000000001', 'kind' => 'business', 'name' => 'Corner Bakery', 'handle' => '@cornerbakery',
        ]);
    };

    $this->threads = function (): Channel {
        $this->enableConnector('threads', ['app_id' => 'th-id', 'app_secret' => 'th-secret-0123456789']);

        return $this->channelWithTokens($this->team, 'threads', new TokenSet('th-token', expiresAt: CarbonImmutable::now()->addDays(50), refreshable: true), [
            'external_id' => '2600000000000001', 'name' => 'Ada', 'handle' => '@ada',
        ]);
    };
});

/*
| Facebook Pages
*/
it('publishes a text post with a link to a Facebook Page', function () {
    $channel = ($this->facebook)();

    Http::fake([
        FB.'/111/feed' => Http::response(['id' => '111_900']),
        FB.'/111_900*' => Http::response(['permalink_url' => 'https://www.facebook.com/111/posts/900', 'id' => '111_900']),
    ]);

    $post = $this->draft($this->user, $this->team, [$channel], 'Fresh bread at seven');
    $this->target($post)->forceFill(['options' => ['link' => 'https://bakery.test/menu']])->save();
    $post = app(SchedulePost::class)->handle($this->user, $post->fresh(), now()->addHour()->toIso8601String());
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);
    $sent = ($this->sent)('/111/feed', 'POST')->sole();

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->external_id)->toBe('111_900')
        ->and($target->external_url)->toBe('https://www.facebook.com/111/posts/900')
        ->and(($this->steps)($post))->toBe(['publish'])
        ->and($sent['message'])->toBe('Fresh bread at seven')
        ->and($sent['link'])->toBe('https://bakery.test/menu')
        // The Page token travels in a header; the address carries only the proof.
        ->and($sent->hasHeader('Authorization', 'Bearer page-token-111'))->toBeTrue()
        ->and($sent->url())->not->toContain('page-token-111')
        ->and($sent['appsecret_proof'])->toBe(hash_hmac('sha256', 'page-token-111', 'fb-secret-0123456789'));
});

it('publishes one photo to Facebook from a public address of the file', function () {
    $channel = ($this->facebook)();
    $photo = $this->media->add($this->team, 'image/jpeg', 2048, 'JPEG');

    Http::fake([
        FB.'/111/photos' => Http::response(['id' => '700', 'post_id' => '111_701']),
        FB.'/111_701*' => Http::response(['permalink_url' => 'https://www.facebook.com/111/posts/701']),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Today\'s loaf', extra: ['media' => [['media_id' => $photo, 'alt_text' => 'A sourdough loaf']]]);
    $this->makeDue($post);
    $this->tick();

    $sent = ($this->sent)('/111/photos')->sole();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($post)->external_id)->toBe('111_701')
        ->and($sent['url'])->toBe("https://media.test/{$photo}")
        ->and($sent['caption'])->toBe('Today\'s loaf')
        ->and($sent['alt_text_custom'])->toBe('A sourdough loaf')
        ->and(isset($sent['published']))->toBeFalse();
});

it('publishes several photos to Facebook: each uploaded unpublished, then one post that attaches them', function () {
    $channel = ($this->facebook)();
    $first = $this->media->add($this->team, 'image/jpeg', 2048, 'ONE');
    $second = $this->media->add($this->team, 'image/png', 2048, 'TWO');

    Http::fake([
        FB.'/111/photos' => Http::sequence()->push(['id' => '801'])->push(['id' => '802']),
        FB.'/111/feed' => Http::sequence()->push(['error' => ['message' => 'Service temporarily unavailable', 'code' => 2, 'is_transient' => true]], 500)->push(['id' => '111_810']),
        // Nothing with this text is on the Page yet: safe to post.
        FB.'/111/feed?*' => Http::response(['data' => [['id' => '111_1', 'message' => 'Something older', 'created_time' => now()->toIso8601String()]]]),
        FB.'/111_810*' => Http::response(['permalink_url' => 'https://www.facebook.com/111/posts/810']),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Two loaves', extra: ['media' => [['media_id' => $first], ['media_id' => $second]]]);
    $this->makeDue($post);

    $this->tick();
    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying);

    $this->travel(61)->seconds();
    $this->tick();

    $uploads = ($this->sent)('/111/photos');
    $feed = ($this->sent)('/111/feed', 'POST');

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($post)->external_id)->toBe('111_810')
        ->and(($this->steps)($post))->toBe(['media:0:upload', 'media:1:upload', 'publish'])
        // The photos are not uploaded again for the retry; the feed is asked before posting again.
        ->and($uploads)->toHaveCount(2)
        ->and($uploads[0]['published'])->toBeFalse()
        ->and($uploads[0]['temporary'])->toBeTrue()
        ->and(($this->sent)('/111/feed', 'GET'))->toHaveCount(1)
        ->and($feed)->toHaveCount(2)
        ->and($feed[1]['attached_media'])->toBe([['media_fbid' => '801'], ['media_fbid' => '802']]);
});

it('uploads a Facebook video in the pieces Facebook asks for, and is published as soon as it is finished', function () {
    $channel = ($this->facebook)();
    $bytes = 'VIDEO-BYTES-0123456789';
    $video = $this->media->add($this->team, 'video/mp4', strlen($bytes), $bytes, width: 1280, height: 720);

    Http::fake([
        FB.'/111/videos' => Http::sequence()
            ->push(['upload_session_id' => 'sess-1', 'video_id' => 'vid-1', 'start_offset' => '0', 'end_offset' => '10'])
            ->push(['start_offset' => '10', 'end_offset' => '22'])
            ->push(['start_offset' => '22', 'end_offset' => '22'])
            ->push(['success' => true]),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'How we bake', extra: ['media' => [['media_id' => $video]]]);
    $this->makeDue($post);
    $this->tick();

    $calls = ($this->sent)('/111/videos');

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($post)->external_id)->toBe('vid-1')
        ->and($this->target($post)->external_url)->toBe('https://www.facebook.com/111/videos/vid-1')
        ->and(($this->steps)($post))->toBe(['video:upload', 'publish'])
        ->and($calls)->toHaveCount(4)
        ->and($calls[0]['upload_phase'])->toBe('start')
        ->and($calls[0]['file_size'])->toBe(22)
        ->and($calls[1]->isMultipart())->toBeTrue()
        ->and($calls[1]->body())->toContain('VIDEO-BYTE')->not->toContain('0123456789')
        ->and($calls[2]->body())->toContain('S-0123456789')
        ->and($calls[3]['upload_phase'])->toBe('finish')
        ->and($calls[3]['upload_session_id'])->toBe('sess-1')
        ->and($calls[3]['description'])->toBe('How we bake');
});

it('finds a Facebook post that went out before a crash instead of posting it twice', function () {
    $channel = ($this->facebook)();
    $connector = app(FacebookConnector::class);
    $request = new PublishRequest('pt_1', 'Did this go out?');
    $step = $connector->plan($request)->steps[0];
    $asked = new Step($step->key, $step->repeatable, ['started_at' => now()->toIso8601String()]);
    $context = app(ChannelContexts::class)->for($channel);

    Http::fake([FB.'/111/feed*' => Http::response(['data' => [
        ['id' => '111_old', 'message' => 'Did this go out?', 'created_time' => now()->subDay()->toIso8601String()],
        ['id' => '111_found', 'message' => 'Did this go out?', 'created_time' => now()->toIso8601String(), 'permalink_url' => 'https://www.facebook.com/111/posts/found'],
    ]])]);

    $found = $connector->reconcile($asked, $request, $context, new Checkpoint);

    expect($step->repeatable)->toBeFalse()
        ->and($found->status)->toBe(StepResult::PUBLISHED)
        ->and($found->externalId)->toBe('111_found')
        ->and($connector->reconcile($asked, new PublishRequest('pt_1', 'Never posted'), $context, new Checkpoint)->status)->toBe(StepResult::ABSENT)
        // A photo without a caption has nothing to match on: nobody can tell.
        ->and($connector->reconcile($asked, new PublishRequest('pt_1', '', [new PublishMedia('m', 'https://media.test/m', 'image/jpeg')]), $context, new Checkpoint))->toBeNull();
});

it('says at planning time what Facebook cannot take', function () {
    $connector = app(FacebookConnector::class);
    $photo = new PublishMedia('p', 'https://media.test/p', 'image/jpeg', 1000);
    $video = new PublishMedia('v', 'https://media.test/v', 'video/mp4', 1000);

    expect(fn () => $connector->plan(new PublishRequest('t', 'x', [$photo, $video])))->toThrow(InvalidInput::class)
        ->and(fn () => $connector->plan(new PublishRequest('t', 'x', [new PublishMedia('w', 'u', 'image/webp')])))->toThrow(InvalidInput::class)
        ->and(fn () => $connector->plan(new PublishRequest('t', '')))->toThrow(InvalidInput::class)
        ->and(fn () => $connector->plan(new PublishRequest('t', 'x', [new PublishMedia('v', 'u', 'video/mp4', 300 * 1024 * 1024)])))->toThrow(NotImplementedYet::class)
        ->and(fn () => $connector->plan(new PublishRequest('t', 'x', postType: 'reel')))->toThrow(NotImplementedYet::class)
        ->and(fn () => $connector->plan(new PublishRequest('t', 'x', options: ['chain' => [['text' => 'two']]])))->toThrow(NotImplementedYet::class);
});

it('holds the post and asks for a reconnect when Facebook says the Page token is dead', function () {
    $channel = ($this->facebook)();

    Http::fake([FB.'/111/feed' => Http::response(['error' => ['message' => 'Error validating access token', 'type' => 'OAuthException', 'code' => 190, 'error_subcode' => 460]], 400)]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Hello');
    $this->makeDue($post);
    $this->tick();

    expect($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($this->target($post)->status)->toBe(PostTargetStatus::Scheduled)
        ->and($this->target($post)->hold_reason)->toBe(HoldReason::ChannelReconnectRequired);
});

it('fails the post for good when Facebook blocks it, and waits when Facebook limits the Page', function () {
    $channel = ($this->facebook)();

    Http::fake([FB.'/111/feed' => Http::sequence()
        ->push(['error' => ['message' => 'Application request limit reached', 'code' => 4]], 400)
        ->push(['error' => ['message' => 'The action attempted has been deemed abusive', 'code' => 368, 'error_subcode' => 1390008]], 400)]);

    $limited = $this->scheduled($this->user, $this->team, [$channel], text: 'First');
    $this->makeDue($limited);
    $this->tick();

    expect($this->target($limited)->status)->toBe(PostTargetStatus::Retrying)
        ->and($this->target($limited)->error_code)->toBe('platform_rate_limited');

    $channel->forceFill(['rate_limited_until' => null])->save();
    $this->travel(301)->seconds();
    $this->tick();

    expect($this->target($limited)->status)->toBe(PostTargetStatus::Failed)
        ->and($this->target($limited)->error_code)->toBe('account_restricted')
        ->and($this->target($limited)->error_message)->toContain('abusive');
});

it('checks a Facebook Page\'s health and needs a reconnect when the Page is gone', function () {
    $channel = ($this->facebook)();

    Http::fake([FB.'/111?*' => Http::sequence()
        ->push(['id' => '111', 'name' => 'Corner Bakery & Cafe', 'username' => 'cornerbakery', 'link' => 'https://www.facebook.com/cornerbakery', 'picture' => ['data' => ['url' => 'https://scontent.test/new.jpg']]])
        ->push(['error' => ['message' => 'Unsupported get request. Object with ID 111 does not exist', 'code' => 100, 'error_subcode' => 33]], 400)]);

    expect(app(CheckChannelHealth::class)->handle($channel))->toBeNull()
        ->and($channel->fresh()->name)->toBe('Corner Bakery & Cafe')
        ->and($channel->fresh()->avatar_url)->toBe('https://scontent.test/new.jpg');

    app(CheckChannelHealth::class)->handle($channel->fresh());

    expect($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired);
});

/*
| Instagram
*/
it('publishes a photo to Instagram: limit, container, wait until it is ready, publish', function () {
    $channel = ($this->instagram)();
    $photo = $this->media->add($this->team, 'image/jpeg', 2048, 'JPEG');
    $me = IG.'/17841400000000001';

    Http::fake([
        $me.'/content_publishing_limit*' => Http::response(['data' => [['quota_usage' => 3, 'config' => ['quota_total' => 50, 'quota_duration' => 86400]]]]),
        $me.'/media' => Http::response(['id' => 'container-1']),
        IG.'/container-1*' => Http::sequence()->push(['status_code' => 'IN_PROGRESS'])->push(['status_code' => 'FINISHED']),
        $me.'/media_publish' => Http::response(['id' => '17900000000000009']),
        IG.'/17900000000000009*' => Http::response(['permalink' => 'https://www.instagram.com/p/Cxyz/']),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Morning bake #bread', extra: ['media' => [['media_id' => $photo, 'alt_text' => 'A loaf']]]);
    $this->makeDue($post);
    $this->tick();

    // Still being prepared: nothing is published yet and the worker is released.
    expect($this->target($post)->status)->toBe(PostTargetStatus::Processing)
        ->and(($this->sent)('/media_publish'))->toHaveCount(0);

    $this->travel(6)->seconds();
    $this->tick();

    $container = ($this->sent)('/17841400000000001/media', 'POST')->first(fn (Request $request) => str_ends_with($request->url(), '/media'));

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($post)->external_id)->toBe('17900000000000009')
        ->and($this->target($post)->external_url)->toBe('https://www.instagram.com/p/Cxyz/')
        ->and(($this->steps)($post))->toBe(['limit', 'container', 'container:ready', 'publish'])
        ->and($container['image_url'])->toBe("https://media.test/{$photo}")
        ->and($container['caption'])->toBe('Morning bake #bread')
        ->and($container['alt_text'])->toBe('A loaf')
        ->and($container->hasHeader('Authorization', 'Bearer ig-token'))->toBeTrue()
        // One container, one publish, however often the status was asked.
        ->and(($this->sent)('/media_publish'))->toHaveCount(1)
        ->and(($this->sent)('/media_publish')[0]['creation_id'])->toBe('container-1');
});

it('publishes an Instagram carousel: a container per item, then the carousel', function () {
    $channel = ($this->instagram)();
    $photo = $this->media->add($this->team, 'image/jpeg', 2048, 'JPEG');
    $video = $this->media->add($this->team, 'video/mp4', 4096, 'MP4');
    $me = IG.'/17841400000000001';

    Http::fake([
        $me.'/content_publishing_limit*' => Http::response(['data' => [['quota_usage' => 0, 'config' => ['quota_total' => 50]]]]),
        $me.'/media' => Http::sequence()->push(['id' => 'child-1'])->push(['id' => 'child-2'])->push(['id' => 'carousel-1']),
        IG.'/child-*' => Http::response(['status_code' => 'FINISHED']),
        IG.'/carousel-1*' => Http::response(['status_code' => 'FINISHED']),
        $me.'/media_publish' => Http::response(['id' => '179001']),
        IG.'/179001*' => Http::response(['permalink' => 'https://www.instagram.com/p/Ccar/']),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Behind the counter', extra: ['media' => [['media_id' => $photo], ['media_id' => $video]]]);
    $this->makeDue($post);
    $this->tick();

    $containers = ($this->sent)('/17841400000000001/media', 'POST')->filter(fn (Request $request) => str_ends_with($request->url(), '/media'))->values();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and(($this->steps)($post))->toBe(['limit', 'media:0:container', 'media:1:container', 'children:ready', 'container', 'container:ready', 'publish'])
        ->and($containers[0]['is_carousel_item'])->toBeTrue()
        ->and($containers[0]['image_url'])->toBe("https://media.test/{$photo}")
        ->and($containers[1]['video_url'])->toBe("https://media.test/{$video}")
        ->and($containers[2]['media_type'])->toBe('CAROUSEL')
        ->and($containers[2]['children'])->toBe('child-1,child-2')
        ->and($containers[2]['caption'])->toBe('Behind the counter');
});

it('publishes a single Instagram video as a Reel', function () {
    $channel = ($this->instagram)();
    $video = $this->media->add($this->team, 'video/mp4', 4096, 'MP4', width: 1080, height: 1920);
    $me = IG.'/17841400000000001';

    Http::fake([
        $me.'/content_publishing_limit*' => Http::response(['data' => [['quota_usage' => 0, 'config' => ['quota_total' => 50]]]]),
        $me.'/media' => Http::response(['id' => 'reel-1']),
        IG.'/reel-1*' => Http::response(['status_code' => 'FINISHED']),
        $me.'/media_publish' => Http::response(['id' => '179002']),
        IG.'/179002*' => Http::response(['permalink' => 'https://www.instagram.com/reel/Cr/']),
    ]);

    $post = $this->draft($this->user, $this->team, [$channel], 'Kneading', ['media' => [['media_id' => $video]]]);
    $this->target($post)->forceFill(['post_type' => 'reel'])->save();
    $post = app(SchedulePost::class)->handle($this->user, $post->fresh(), now()->addHour()->toIso8601String());
    $this->makeDue($post);
    $this->tick();

    $container = ($this->sent)('/17841400000000001/media', 'POST')->first(fn (Request $request) => str_ends_with($request->url(), '/media'));

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($container['media_type'])->toBe('REELS')
        ->and($container['video_url'])->toBe("https://media.test/{$video}");
});

it('waits instead of failing when the Instagram account has used its posts for the day', function () {
    $channel = ($this->instagram)();
    $photo = $this->media->add($this->team, 'image/jpeg', 2048, 'JPEG');

    Http::fake([IG.'/17841400000000001/content_publishing_limit*' => Http::response(['data' => [['quota_usage' => 50, 'config' => ['quota_total' => 50]]]])]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'One more', extra: ['media' => [['media_id' => $photo]]]);
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying)
        ->and($this->target($post)->error_code)->toBe('platform_rate_limited')
        ->and($channel->fresh()->rate_limited_until->isFuture())->toBeTrue()
        // Nothing was prepared.
        ->and(($this->sent)('/media', 'POST'))->toHaveCount(0);
});

it('fails an Instagram post in plain words when the media cannot be processed', function () {
    $channel = ($this->instagram)();
    $photo = $this->media->add($this->team, 'image/jpeg', 2048, 'JPEG');
    $me = IG.'/17841400000000001';

    Http::fake([
        $me.'/content_publishing_limit*' => Http::response(['data' => []]),
        $me.'/media' => Http::response(['id' => 'container-1']),
        IG.'/container-1*' => Http::response(['status_code' => 'ERROR', 'status' => 'Error: Unsupported image format']),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Oops', extra: ['media' => [['media_id' => $photo]]]);
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Failed)
        ->and($this->target($post)->error_code)->toBe('media_rejected')
        ->and($this->target($post)->error_message)->toContain('Unsupported image format')
        ->and(($this->sent)('/media_publish'))->toHaveCount(0);
});

it('prepares the Instagram media again when the container expired before it was published', function () {
    $channel = ($this->instagram)();
    $photo = $this->media->add($this->team, 'image/jpeg', 2048, 'JPEG');
    $me = IG.'/17841400000000001';

    Http::fake([
        $me.'/content_publishing_limit*' => Http::response(['data' => []]),
        $me.'/media' => Http::sequence()->push(['id' => 'container-1'])->push(['id' => 'container-2']),
        IG.'/container-1*' => Http::response(['status_code' => 'EXPIRED']),
        IG.'/container-2*' => Http::response(['status_code' => 'FINISHED']),
        $me.'/media_publish' => Http::response(['id' => '17900000000000010']),
        IG.'/17900000000000010*' => Http::response(['permalink' => 'https://www.instagram.com/p/Cnew/']),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Late bake', extra: ['media' => [['media_id' => $photo]]]);
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying)
        ->and($this->target($post)->error_detail['restart_from'])->toBe('container')
        // The daily limit check before it is kept; the expired container is not.
        ->and(($this->steps)($post))->toBe(['limit'])
        ->and(($this->sent)('/media_publish'))->toHaveCount(0);

    $this->travel(6)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and(($this->sent)('/media_publish')->sole()['creation_id'])->toBe('container-2');
});

it('prepares a Threads part again when its container expired, without touching the part already posted', function () {
    $channel = ($this->threads)();
    $me = TH.'/2600000000000001';

    Http::fake([
        $me.'/threads' => Http::sequence()->push(['id' => 'c-1'])->push(['id' => 'c-2'])->push(['id' => 'c-3']),
        TH.'/c-1*' => Http::response(['status' => 'FINISHED']),
        TH.'/c-2*' => Http::response(['status' => 'EXPIRED']),
        TH.'/c-3*' => Http::response(['status' => 'FINISHED']),
        $me.'/threads_publish' => Http::sequence()->push(['id' => '18000000000000001'])->push(['id' => '18000000000000002']),
        TH.'/18000000000000001*' => Http::response(['permalink' => 'https://www.threads.net/@ada/post/one']),
        TH.'/18000000000000002*' => Http::response(['permalink' => 'https://www.threads.net/@ada/post/two']),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'One', extra: ['chain' => [['text' => 'Two']]]);
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying)
        ->and(($this->sent)('/threads_publish'))->toHaveCount(1);

    $this->travel(6)->seconds();
    $this->tick();

    $published = ($this->sent)('/threads_publish');

    // The first part was published once; only the second part was prepared again.
    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($published)->toHaveCount(2)
        ->and($published[0]['creation_id'])->toBe('c-1')
        ->and($published[1]['creation_id'])->toBe('c-3');
});

it('asks the Instagram container whether an unanswered publish happened', function () {
    $channel = ($this->instagram)();
    $connector = app(InstagramConnector::class);
    $request = new PublishRequest('pt_1', 'Did this go out?', [new PublishMedia('m', 'https://media.test/m', 'image/jpeg', 1000)]);
    $step = collect($connector->plan($request)->steps)->firstWhere('key', 'publish');
    $asked = new Step($step->key, $step->repeatable, ['started_at' => now()->toIso8601String()]);
    $context = app(ChannelContexts::class)->for($channel);
    $done = new Checkpoint(['container' => ['id' => 'container-1']]);

    Http::fake([
        IG.'/container-1*' => Http::sequence()->push(['status_code' => 'FINISHED'])->push(['status_code' => 'PUBLISHED'])->push(['status_code' => 'PUBLISHED'])->push(['status_code' => 'EXPIRED']),
        IG.'/17841400000000001/media*' => Http::sequence()
            ->push(['data' => [['id' => '179009', 'caption' => 'Did this go out?', 'permalink' => 'https://www.instagram.com/p/C9/', 'timestamp' => now()->toIso8601String()]]])
            ->push(['data' => []]),
    ]);

    expect($step->repeatable)->toBeFalse()
        // Finished and not published: it certainly did not go out.
        ->and($connector->reconcile($asked, $request, $context, $done)->status)->toBe(StepResult::ABSENT);

    $found = $connector->reconcile($asked, $request, $context, $done);
    $unnamed = $connector->reconcile($asked, $request, $context, $done);

    expect($found->status)->toBe(StepResult::PUBLISHED)
        ->and($found->externalId)->toBe('179009')
        ->and($found->url)->toBe('https://www.instagram.com/p/C9/')
        // Out, but the post cannot be found: the container stands in, without a link.
        ->and($unnamed->status)->toBe(StepResult::PUBLISHED)
        ->and($unnamed->externalId)->toBe('container-1')
        ->and($unnamed->url)->toBeNull()
        ->and($connector->reconcile($asked, $request, $context, $done))->toBeNull();
});

it('says at planning time what Instagram cannot take', function () {
    $connector = app(InstagramConnector::class);
    $jpeg = new PublishMedia('p', 'https://media.test/p', 'image/jpeg', 1000, width: 1080, height: 1080);

    expect(fn () => $connector->plan(new PublishRequest('t', 'No media')))->toThrow(InvalidInput::class)
        ->and(fn () => $connector->plan(new PublishRequest('t', 'x', [new PublishMedia('p', 'u', 'image/png', 1000)])))->toThrow(InvalidInput::class)
        ->and(fn () => $connector->plan(new PublishRequest('t', 'x', [new PublishMedia('p', 'u', 'image/jpeg', 1000, width: 1000, height: 3000)])))->toThrow(InvalidInput::class)
        ->and(fn () => $connector->plan(new PublishRequest('t', 'x', [$jpeg], postType: 'reel')))->toThrow(InvalidInput::class)
        ->and(fn () => $connector->plan(new PublishRequest('t', str_repeat('#tag ', 31), [$jpeg])))->toThrow(InvalidInput::class)
        ->and(fn () => $connector->plan(new PublishRequest('t', 'x', [$jpeg], postType: 'story')))->toThrow(NotImplementedYet::class)
        ->and(fn () => $connector->delete('1', app(ChannelContexts::class)->for(($this->instagram)())))->toThrow(NotImplementedYet::class)
        // The first comment travels as data; nothing in the plan posts it.
        ->and(array_map(fn (Step $step) => $step->key, $connector->plan(new PublishRequest('t', 'x', [$jpeg], ['first_comment' => 'Link in bio']))->steps))
        ->toBe(['limit', 'container', 'container:ready', 'publish']);
});

/*
| Threads
*/
it('publishes a thread to Threads: every part is a container, a wait and a publish, replying to the part before', function () {
    $channel = ($this->threads)();
    $image = $this->media->add($this->team, 'image/png', 2048, 'PNG');
    $me = TH.'/2600000000000001';

    Http::fake([
        $me.'/threads' => Http::sequence()->push(['id' => 'c-1'])->push(['id' => 'c-2'])->push(['id' => 'c-3']),
        TH.'/c-*' => Http::response(['status' => 'FINISHED']),
        $me.'/threads_publish' => Http::sequence()->push(['id' => 'post-1'])->push(['id' => 'post-2'])->push(['id' => 'post-3']),
        TH.'/post-1*' => Http::response(['permalink' => 'https://www.threads.com/@ada/post/Abc']),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'One', extra: [
        'chain' => [['text' => 'Two', 'media' => [['media_id' => $image, 'alt_text' => 'A chart']]], ['text' => 'Three']],
    ]);
    $this->makeDue($post);
    $this->tick();

    $containers = ($this->sent)('/2600000000000001/threads', 'POST')->filter(fn (Request $request) => str_ends_with($request->url(), '/threads'))->values();
    $publishes = ($this->sent)('/threads_publish');

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        // The target is the first post of the thread.
        ->and($this->target($post)->external_id)->toBe('post-1')
        ->and($this->target($post)->external_url)->toBe('https://www.threads.com/@ada/post/Abc')
        ->and(($this->steps)($post))->toBe([
            'container', 'container:ready', 'publish',
            'thread:1:container', 'thread:1:container:ready', 'thread:1:publish',
            'thread:2:container', 'thread:2:container:ready', 'thread:2:publish',
        ])
        ->and($containers[0]['media_type'])->toBe('TEXT')
        ->and($containers[0]['text'])->toBe('One')
        ->and(isset($containers[0]['reply_to_id']))->toBeFalse()
        ->and($containers[1]['media_type'])->toBe('IMAGE')
        ->and($containers[1]['image_url'])->toBe("https://media.test/{$image}")
        ->and($containers[1]['alt_text'])->toBe('A chart')
        ->and($containers[1]['reply_to_id'])->toBe('post-1')
        ->and($containers[2]['reply_to_id'])->toBe('post-2')
        ->and($publishes->map(fn (Request $request) => $request['creation_id'])->all())->toBe(['c-1', 'c-2', 'c-3'])
        ->and($publishes[0]->hasHeader('Authorization', 'Bearer th-token'))->toBeTrue();
});

it('publishes a Threads carousel and waits while a video is prepared', function () {
    $channel = ($this->threads)();
    $image = $this->media->add($this->team, 'image/jpeg', 2048, 'JPEG');
    $video = $this->media->add($this->team, 'video/mp4', 4096, 'MP4');
    $me = TH.'/2600000000000001';

    Http::fake([
        $me.'/threads' => Http::sequence()->push(['id' => 'k-1'])->push(['id' => 'k-2'])->push(['id' => 'car-1']),
        TH.'/k-1*' => Http::response(['status' => 'FINISHED']),
        TH.'/k-2*' => Http::sequence()->push(['status' => 'IN_PROGRESS'])->push(['status' => 'FINISHED']),
        TH.'/car-1*' => Http::response(['status' => 'FINISHED']),
        $me.'/threads_publish' => Http::response(['id' => 'post-9']),
        TH.'/post-9*' => Http::response(['permalink' => 'https://www.threads.com/@ada/post/Car']),
    ]);

    $post = $this->scheduled($this->user, $this->team, [$channel], text: 'Both', extra: ['media' => [['media_id' => $image], ['media_id' => $video]]]);
    $this->makeDue($post);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Processing);

    $this->travel(21)->seconds();
    $this->tick();

    $containers = ($this->sent)('/2600000000000001/threads', 'POST')->filter(fn (Request $request) => str_ends_with($request->url(), '/threads'))->values();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($containers)->toHaveCount(3)
        ->and($containers[0]['is_carousel_item'])->toBeTrue()
        ->and($containers[1]['media_type'])->toBe('VIDEO')
        ->and($containers[2]['media_type'])->toBe('CAROUSEL')
        ->and($containers[2]['children'])->toBe('k-1,k-2')
        ->and($containers[2]['text'])->toBe('Both');
});

it('asks the Threads container whether an unanswered publish happened', function () {
    $channel = ($this->threads)();
    $connector = app(ThreadsConnector::class);
    $request = new PublishRequest('pt_1', 'One', options: ['chain' => [['text' => 'Two'], ['text' => 'Three']]]);
    $steps = collect($connector->plan($request)->steps)->keyBy('key');
    $context = app(ChannelContexts::class)->for($channel);
    $ask = fn (string $key) => new Step($key, false, [...$steps[$key]->payload, 'started_at' => now()->toIso8601String()]);
    $done = new Checkpoint([
        'container' => ['id' => 'c-1'],
        'publish' => ['id' => 'post-1', 'permalink' => 'https://www.threads.com/@ada/post/Abc'],
        'thread:1:container' => ['id' => 'c-2'],
        'thread:2:container' => ['id' => 'c-3'],
    ]);

    Http::fake([
        TH.'/c-1*' => Http::response(['status' => 'FINISHED']),
        TH.'/c-2*' => Http::response(['status' => 'PUBLISHED']),
        TH.'/c-3*' => Http::response(['status' => 'PUBLISHED']),
        TH.'/2600000000000001/replies*' => Http::sequence()
            ->push(['data' => [['id' => 'post-2', 'text' => 'Two', 'timestamp' => now()->toIso8601String()]]])
            ->push(['data' => []])
            ->push(['data' => []]),
    ]);

    $middle = $connector->reconcile($ask('thread:1:publish'), $request, $context, $done);

    expect($steps['publish']->repeatable)->toBeFalse()
        ->and($connector->reconcile($ask('publish'), $request, $context, $done)->status)->toBe(StepResult::ABSENT)
        // A middle part that is out and can be found: the thread goes on from it.
        ->and($middle->status)->toBe(StepResult::DONE)
        ->and($middle->data['id'])->toBe('post-2')
        // Out, but not to be found: nobody can tell what the next part should reply to.
        ->and($connector->reconcile($ask('thread:1:publish'), $request, $context, $done))->toBeNull();

    // The last part needs no ID of its own: the thread is published as its first post.
    $last = $connector->reconcile($ask('thread:2:publish'), $request, $context, $done);

    expect($last->status)->toBe(StepResult::PUBLISHED)
        ->and($last->externalId)->toBe('post-1')
        ->and($last->url)->toBe('https://www.threads.com/@ada/post/Abc');
});

it('says at planning time what Threads cannot take, and deletes a post', function () {
    $connector = app(ThreadsConnector::class);
    $context = app(ChannelContexts::class)->for(($this->threads)());

    Http::fake([TH.'/post-1*' => Http::response(['success' => true, 'deleted_id' => 'post-1'])]);

    $connector->delete('post-1', $context);

    expect(fn () => $connector->plan(new PublishRequest('t', '')))->toThrow(InvalidInput::class)
        ->and(fn () => $connector->plan(new PublishRequest('t', 'x', [new PublishMedia('g', 'u', 'image/gif', 1000)])))->toThrow(InvalidInput::class)
        ->and(fn () => $connector->plan(new PublishRequest('t', 'x', options: ['chain' => [['text' => '']]])))->toThrow(InvalidInput::class)
        ->and(fn () => $connector->plan(new PublishRequest('t', 'https://a.test https://b.test https://c.test https://d.test https://e.test https://f.test')))->toThrow(InvalidInput::class)
        ->and(($this->sent)('/post-1', 'DELETE'))->toHaveCount(1);
});

it('declares honest manifests for the three Meta platforms', function () {
    $registry = $this->registry();
    $facebook = $registry->get('facebook')->manifest();
    $instagram = $registry->get('instagram')->manifest();
    $threads = $registry->get('threads')->manifest();

    expect(array_map(fn ($type) => $type->key, $facebook->postTypes))->toBe(['feed'])
        ->and($facebook->postType('feed')->mediaMax)->toBe(10)
        ->and($facebook->features['thread'])->toBeFalse()
        ->and(array_map(fn ($type) => $type->key, $instagram->postTypes))->toBe(['feed', 'reel'])
        ->and($instagram->postType('feed')->mediaMin)->toBe(1)
        ->and($instagram->postType('feed')->textMax)->toBe(2200)
        ->and($instagram->features['deletePost'])->toBeFalse()
        ->and($instagram->features['firstComment'])->toBeTrue()
        ->and($threads->postType('feed')->textMax)->toBe(500)
        ->and($threads->postType('feed')->mediaMax)->toBe(20)
        ->and($threads->features['thread'])->toBeTrue();
});
