<?php

use App\Connectors\Exceptions\PermanentError;
use App\Enums\PostTargetStatus;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $this->second = $this->fakeChannel($this->team, ['name' => 'Brand on X']);
    $this->key = $this->apiKey($this->user, $this->team);
});

/*
| E26 · GET /post_targets
*/
it('lists every target as a flat feed, by time', function () {
    $later = $this->scheduled($this->user, $this->team, [$this->channel, $this->second], '+3 days', 'Later');
    $sooner = $this->scheduled($this->user, $this->team, [$this->channel], '+1 day', 'Sooner');
    $draft = $this->draft($this->user, $this->team, [$this->second], 'A draft');

    $response = $this->api($this->key, 'GET', 'post_targets')->assertOk()->assertJsonCount(4, 'data')->assertJsonPath('next_cursor', null);

    $soonerTarget = $this->target($sooner);

    $response->assertJsonPath('data.0', [
        'id' => $this->targetId($soonerTarget->id),
        'post_id' => $this->postId($sooner->id),
        'channel_id' => $this->chId($this->channel->id),
        'platform' => 'x',
        'post_type' => 'feed',
        'status' => 'scheduled',
        'text' => null,
        'media' => null,
        'scheduled_at' => '2026-11-19T02:00:00Z',
        'published_at' => null,
        'options' => [],
        'platform_post_id' => null,
        'permalink' => null,
        'attempts' => 0,
        'next_attempt_at' => null,
        'hold' => null,
        'error' => null,
        'created_at' => '2026-11-18T02:00:00Z',
        'updated_at' => '2026-11-18T02:00:00Z',
    ]);

    // By time, the draft (no time) last.
    expect($response->json('data.*.post_id'))->toBe([$this->postId($sooner->id), $this->postId($later->id), $this->postId($later->id), $this->postId($draft->id)])
        ->and($this->api($this->key, 'GET', 'post_targets?sort=-scheduled_at')->json('data.*.post_id'))
        ->toBe([$this->postId($later->id), $this->postId($later->id), $this->postId($sooner->id), $this->postId($draft->id)]);
});

it('filters targets and pages them', function () {
    $this->fake->on('publish', new PermanentError('Rejected.'));

    $failed = $this->scheduled($this->user, $this->team, [$this->channel], text: 'Fails');
    $this->makeDue($failed);
    $this->tick();

    $published = $this->scheduled($this->user, $this->team, [$this->second], text: 'Goes out');
    $this->makeDue($published);
    $this->tick();

    $this->travel(5)->minutes();

    $waiting = $this->scheduled($this->user, $this->team, [$this->channel, $this->second], '+2 days', 'Waits');
    $this->draft($this->user, $this->team, [$this->channel], 'A draft');

    $count = fn (string $query) => count($this->api($this->key, 'GET', "post_targets{$query}")->assertOk()->json('data'));

    expect($count(''))->toBe(5)
        ->and($count('?status=scheduled'))->toBe(2)
        ->and($count('?status=failed,published'))->toBe(2)
        ->and($count('?status=draft'))->toBe(1)
        ->and($count('?error_class=user_error'))->toBe(1)
        ->and($count('?error_class=retry'))->toBe(0)
        ->and($count('?channel_id='.$this->chId($this->second->id)))->toBe(2)
        ->and($count('?channel_id='.$this->chId($this->second->id).'&status=scheduled'))->toBe(1)
        ->and($count('?post_id='.$this->postId($waiting->id)))->toBe(2)
        ->and($count('?post_id='.$this->postId($waiting->id).','.$this->postId($failed->id)))->toBe(3)
        ->and($count('?platform=x'))->toBe(5)
        ->and($count('?platform=mastodon'))->toBe(0)
        ->and($count('?from=2026-11-20T00:00:00Z'))->toBe(2)
        ->and($count('?to=2026-11-20T00:00:00Z'))->toBe(2)
        ->and($count('?updated_since=2026-11-18T02:03:00Z'))->toBe(3);

    expect($this->api($this->key, 'GET', 'post_targets?sort=-published_at&limit=1')->json('data.0.post_id'))->toBe($this->postId($published->id));

    $ids = [];
    $cursor = null;

    do {
        $page = $this->api($this->key, 'GET', 'post_targets?limit=2'.($cursor === null ? '' : "&cursor={$cursor}"))->assertOk();
        $ids = [...$ids, ...$page->json('data.*.id')];
        $cursor = $page->json('next_cursor');
    } while ($cursor !== null);

    expect($ids)->toHaveCount(5)->and(array_unique($ids))->toHaveCount(5);

    $this->api($this->key, 'GET', 'post_targets?status=queued')->assertUnprocessable()->assertJsonPath('errors.0.field', 'status');
    $this->api($this->key, 'GET', 'post_targets?error_class=oops')->assertUnprocessable()->assertJsonPath('errors.0.field', 'error_class');
});

it('leaves out the targets of deleted posts', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);

    $this->api($this->key, 'GET', 'post_targets')->assertJsonCount(1, 'data');
    $this->api($this->key, 'DELETE', 'posts/'.$this->postId($post->id))->assertNoContent();
    $this->api($this->key, 'GET', 'post_targets')->assertJsonCount(0, 'data');
});

/*
| E27 · PATCH /post_targets/{id}
*/
it('changes one target\'s own text and options and leaves the others alone', function () {
    $file = $this->media->add($this->team);
    $post = $this->draft($this->user, $this->team, [$this->channel, $this->second]);
    $first = $this->target($post, $this->channel);
    $other = $this->target($post, $this->second);

    $this->api($this->key, 'PATCH', 'post_targets/'.$this->targetId($first->id), [
        'text' => 'Only for Ada',
        'media' => [['media_id' => $this->mediaId($file), 'alt_text' => 'A cat']],
        'options' => ['reply_control' => 'following'],
    ])->assertOk()
        ->assertJsonPath('id', $this->targetId($first->id))
        ->assertJsonPath('text', 'Only for Ada')
        ->assertJsonPath('media', [['media_id' => $this->mediaId($file), 'alt_text' => 'A cat']])
        ->assertJsonPath('options', ['reply_control' => 'following']);

    expect($other->fresh()->body_override)->toBeNull()
        ->and($other->fresh()->has_media_override)->toBeFalse()
        ->and($other->fresh()->options)->toBeNull();

    // Null takes a target's own text and media away again; the other fields stay.
    $this->api($this->key, 'PATCH', 'post_targets/'.$this->targetId($first->id), ['text' => null, 'media' => null])->assertOk()
        ->assertJsonPath('text', null)
        ->assertJsonPath('media', null)
        ->assertJsonPath('options', ['reply_control' => 'following']);

    $this->api($this->key, 'GET', 'posts/'.$this->postId($post->id))->assertOk()->assertJsonCount(2, 'targets')->assertJsonPath('text', 'Hello world');
});

it('moves one scheduled target to another time', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel, $this->second], '+1 day');
    $first = $this->target($post, $this->channel);
    $other = $this->target($post, $this->second);

    $this->api($this->key, 'PATCH', 'post_targets/'.$this->targetId($first->id), ['scheduled_at' => '2026-12-24T10:00:00+08:00'])->assertOk()
        ->assertJsonPath('status', 'scheduled')
        ->assertJsonPath('scheduled_at', '2026-12-24T02:00:00Z');

    expect($other->fresh()->scheduled_at->toIso8601String())->toBe('2026-11-19T02:00:00+00:00')
        ->and($first->fresh()->has_time_override)->toBeTrue()
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(1)
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-11-01')))->toBe(1);

    $this->api($this->key, 'PATCH', 'post_targets/'.$this->targetId($first->id), ['scheduled_at' => '2026-12-24T10:00:00'])
        ->assertUnprocessable()->assertJsonPath('errors.0.code', 'invalid_timestamp');

    $this->api($this->key, 'PATCH', 'post_targets/'.$this->targetId($first->id), ['scheduled_at' => '2026-01-01T00:00:00Z'])
        ->assertUnprocessable()->assertJsonPath('errors.0.code', 'in_the_past');
});

it('takes a failed target back to draft when it is changed, with its new time', function () {
    $this->fake->on('publish', new PermanentError('Rejected.'));

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);
    expect($target->status)->toBe(PostTargetStatus::Failed);

    $this->api($this->key, 'PATCH', 'post_targets/'.$this->targetId($target->id), ['text' => 'Fixed', 'scheduled_at' => '2026-12-05T01:00:00Z'])->assertOk()
        ->assertJsonPath('status', 'draft')
        ->assertJsonPath('text', 'Fixed')
        ->assertJsonPath('scheduled_at', '2026-12-05T01:00:00Z')
        ->assertJsonPath('error', null);

    // Scheduling the post then keeps the target's own time.
    $this->api($this->key, 'PATCH', 'posts/'.$this->postId($post->id), ['schedule' => ['mode' => 'at', 'at' => '2026-12-01T01:00:00Z']])->assertOk()
        ->assertJsonPath('status', 'scheduled')
        ->assertJsonPath('targets.0.scheduled_at', '2026-12-05T01:00:00Z');
});

it('refuses a change that no longer fits the channel', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $target = $this->target($post);

    $this->api($this->key, 'PATCH', 'post_targets/'.$this->targetId($target->id), ['text' => str_repeat('x', 300)])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'preflight_failed')
        ->assertJsonPath('issues.0.code', 'text_too_long')
        ->assertJsonPath('issues.0.channel_id', $this->chId($this->channel->id));

    expect($target->fresh()->body_override)->toBeNull();
});

it('refuses to change a target that went out, an empty body and unknown fields', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    $this->tick();

    $path = 'post_targets/'.$this->targetId($this->target($post)->id);

    $this->api($this->key, 'PATCH', $path, ['text' => 'Too late'])
        ->assertConflict()
        ->assertJsonPath('code', 'invalid_state')
        ->assertJsonPath('current_status', 'published')
        ->assertJsonPath('allowed_statuses', ['draft', 'scheduled', 'failed']);

    $this->api($this->key, 'PATCH', $path, [])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
    $this->api($this->key, 'PATCH', $path, ['status' => 'draft'])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');
    $this->api($this->key, 'PATCH', 'post_targets/pt_nothing', ['text' => 'x'])->assertNotFound()->assertJsonPath('resource', 'post_target');

    expect(PostTarget::query()->sole()->status)->toBe(PostTargetStatus::Published);
});
