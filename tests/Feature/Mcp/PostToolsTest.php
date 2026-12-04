<?php

use App\Connectors\Exceptions\PermanentError;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Mcp\Tools\CreatePost;
use App\Mcp\Tools\DeletePost;
use App\Mcp\Tools\DuplicatePost;
use App\Mcp\Tools\GetPost;
use App\Mcp\Tools\ListPosts;
use App\Mcp\Tools\PublishPost;
use App\Mcp\Tools\ReschedulePost;
use App\Mcp\Tools\RetryPost;
use App\Mcp\Tools\SchedulePost;
use App\Mcp\Tools\UnschedulePost;
use App\Mcp\Tools\UpdatePost;
use App\Mcp\Tools\ValidatePost;
use App\Models\Post;
use Carbon\CarbonImmutable;
use Tests\Feature\Mcp\Support\UsesMcp;

uses(UsesMcp::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->mcpWorkspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X', 'handle' => '@ada', 'position' => 1]);

    $this->actingThroughMcp($this->user, $this->team);
});

/*
| create_post
*/
it('creates a draft with text, media, a thread and a channel', function () {
    $file = $this->media->add($this->team);

    $this->tool(CreatePost::class, [
        'text' => 'Hello from an agent',
        'media_ids' => [$file],
        'thread' => ['Second post', 'Third post'],
        'channels' => ['@ada'],
    ])->assertOk()
        ->assertSee('Saved as a draft for 1 channel(s).')
        ->assertStructuredContentPaths([
            'status' => 'draft',
            'text' => 'Hello from an agent',
            'scheduled_at' => null,
            'timezone' => 'Asia/Kuala_Lumpur',
            'author' => $this->user->name,
            'media_ids' => [$file],
            'thread.0.text' => 'Second post',
            'thread.1.text' => 'Third post',
            'targets.0.channel_id' => $this->channel->id,
            'targets.0.channel' => 'Ada on X',
            'targets.0.status' => 'draft',
            'resolved_channels.0.channel_id' => $this->channel->id,
        ])
        ->assertStructuredContentPath('allowed_actions', fn ($actions) => in_array('schedule', $actions, true) && in_array('publish_now', $actions, true));

    $post = Post::query()->sole();

    expect($post->origin)->toBe('mcp')
        ->and($post->team_id)->toBe($this->team->id)
        ->and($post->author_id)->toBe($this->user->id)
        ->and($post->status)->toBe(PostStatus::Draft)
        ->and($this->fake->calls)->toBe([]);
});

it('saves a draft that does not fit, and says what is wrong when asked', function () {
    $this->tool(CreatePost::class, ['text' => str_repeat('x', 300), 'channels' => [$this->channel->id]])
        ->assertOk()
        ->assertStructuredContentPath('status', 'draft');

    $this->tool(GetPost::class, ['post_id' => Post::query()->sole()->id])
        ->assertOk()
        ->assertStructuredContentPaths([
            'validation.valid' => false,
            'validation.issues.0.code' => 'text_too_long',
            'validation.issues.0.severity' => 'error',
            'validation.issues.0.channel_id' => $this->channel->id,
            'validation.issues.0.limit' => 280,
            'validation.issues.0.actual' => 300,
        ])
        ->assertStructuredContentPath('validation.issues.0.message', fn ($message) => is_string($message) && $message !== '');
});

it('schedules a post for a time given with an offset', function () {
    $this->tool(CreatePost::class, [
        'text' => 'Promo 12.12 starts tomorrow!',
        'channels' => [$this->channel->id],
        'schedule' => ['mode' => 'at', 'at' => '2026-12-11T09:00:00+08:00'],
    ])->assertOk()
        ->assertSee('Scheduled for 2026-12-11T09:00:00+08:00 (Asia/Kuala_Lumpur)')
        ->assertStructuredContentPaths([
            'status' => 'scheduled',
            'scheduled_at' => '2026-12-11T01:00:00+00:00',
            'local_time' => '2026-12-11T09:00:00+08:00',
            'targets.0.status' => 'scheduled',
        ]);

    expect(auditEntry('post.scheduled')?->actor_id)->toBe($this->user->id)
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(1);
});

it('reads a time without an offset in the workspace timezone', function () {
    $this->tool(CreatePost::class, ['text' => 'Hi', 'channels' => [$this->channel->id], 'schedule' => ['at' => '2026-12-11T09:00']])
        ->assertOk()
        ->assertStructuredContentPath('scheduled_at', '2026-12-11T01:00:00+00:00');
});

it('saves nothing when a post that should be scheduled does not fit, and lists the issues', function () {
    $this->tool(CreatePost::class, [
        'text' => str_repeat('x', 300),
        'channels' => [$this->channel->id],
        'schedule' => ['mode' => 'at', 'at' => '2026-12-11T09:00:00+08:00'],
    ])->assertHasErrors()
        ->assertSee('nothing was scheduled')
        ->assertStructuredContentPaths([
            'code' => 'preflight_failed',
            'status' => 422,
            'valid' => false,
            'issues.0.code' => 'text_too_long',
            'issues.0.channel_id' => $this->channel->id,
            'issues.0.limit' => 280,
            'issues.0.actual' => 300,
        ]);

    $this->tool(CreatePost::class, ['text' => 'No channel', 'schedule' => ['mode' => 'now']])
        ->assertHasErrors()
        ->assertStructuredContentPath('issues.0.code', 'targets_required');

    expect(Post::query()->count())->toBe(0)->and($this->fake->calls)->toBe([]);
});

it('refuses a time that has passed or cannot be read, and saves nothing', function () {
    $this->tool(CreatePost::class, ['text' => 'Late', 'channels' => [$this->channel->id], 'schedule' => ['mode' => 'at', 'at' => '2026-11-01T09:00:00+08:00']])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'validation_failed')
        ->assertStructuredContentPath('errors.0.field', 'schedule.at');

    $this->tool(CreatePost::class, ['text' => 'When', 'channels' => [$this->channel->id], 'schedule' => ['mode' => 'at', 'at' => 'next tuesday']])
        ->assertStructuredContentPath('code', 'validation_failed');

    $this->tool(CreatePost::class, ['text' => 'When', 'channels' => [$this->channel->id], 'schedule' => ['mode' => 'at']])
        ->assertStructuredContentPath('code', 'validation_failed');

    expect(Post::query()->count())->toBe(0);
});

it('publishes now and reports the result per channel', function () {
    $this->tool(CreatePost::class, ['text' => 'Going out now', 'channels' => [$this->channel->id], 'schedule' => ['mode' => 'now']])
        ->assertOk()
        ->assertSee('Publishing now');

    $post = Post::query()->sole();

    expect($this->fake->count('publish'))->toBe(1);

    $this->tool(GetPost::class, ['post_id' => $post->id])
        ->assertOk()
        ->assertSee('Post is published.')
        ->assertStructuredContentPaths([
            'status' => 'published',
            'targets.0.status' => 'published',
            'targets.0.permalink' => 'https://fake.example/'.$this->target($post)->id,
        ])
        ->assertStructuredContentMissingPath('validation');
});

it('returns the first post when a call is repeated with the same idempotency key', function () {
    $arguments = ['text' => 'Only once', 'channels' => [$this->channel->id], 'idempotency_key' => 'call-42'];

    $this->tool(CreatePost::class, $arguments)->assertOk()->assertStructuredContentMissingPath('idempotent_replay');
    $id = Post::query()->sole()->id;

    $this->tool(CreatePost::class, $arguments)
        ->assertOk()
        ->assertStructuredContentPaths(['id' => $id, 'idempotent_replay' => true]);

    $this->tool(CreatePost::class, [...$arguments, 'idempotency_key' => 'call-43'])->assertOk();

    expect(Post::query()->count())->toBe(2);
});

/*
| validate_post
*/
it('validates content without saving anything', function () {
    $this->tool(ValidatePost::class, ['text' => str_repeat('x', 300), 'channels' => ['@ada']])
        ->assertOk()
        ->assertSee('1 problem')
        ->assertStructuredContentPaths([
            'valid' => false,
            'issues.0.code' => 'text_too_long',
            'issues.0.channel_id' => $this->channel->id,
            'channels.0.channel_id' => $this->channel->id,
            'channels.0.text_length' => 300,
            'channels.0.text_max' => 280,
            'resolved_channels.0.name' => 'Ada on X',
        ]);

    $this->tool(ValidatePost::class, ['text' => 'Fits fine', 'channels' => [$this->channel->id]])
        ->assertOk()
        ->assertSee('The post fits every channel.')
        ->assertStructuredContentPaths(['valid' => true, 'issues' => []]);

    expect(Post::query()->count())->toBe(0);
});

it('validates a saved post', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel], '');

    $this->tool(ValidatePost::class, ['post_id' => $post->id])
        ->assertOk()
        ->assertStructuredContentPaths(['valid' => false, 'issues.0.code' => 'text_required']);

    expect(Post::query()->count())->toBe(1);
});

/*
| update_post
*/
it('changes only what is sent', function () {
    $file = $this->media->add($this->team);
    $post = $this->draft($this->user, $this->team, [$this->channel], 'Before', ['media' => [['media_id' => $file]]]);

    $this->tool(UpdatePost::class, ['post_id' => $post->id, 'text' => 'After'])
        ->assertOk()
        ->assertSee('Saved.')
        ->assertStructuredContentPaths([
            'text' => 'After',
            'media_ids' => [$file],
            'targets.0.channel_id' => $this->channel->id,
            'revision' => 2,
            'validation.valid' => true,
        ]);

    $this->tool(UpdatePost::class, ['post_id' => $post->id])->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');
});

it('replaces the channels and keeps what a remaining channel already had', function () {
    $second = $this->fakeChannel($this->team, ['name' => 'Brand on X', 'handle' => '@brand', 'position' => 2]);
    $post = $this->draft($this->user, $this->team, [$this->channel], 'Hello', [
        'targets' => [['channel_id' => $this->channel->id, 'text' => 'Hello, but for Ada']],
    ]);

    // Targets are listed in the order they were added.
    $this->travel(5)->seconds();

    $this->tool(UpdatePost::class, [
        'post_id' => $post->id,
        'channels' => [$this->channel->id, '@brand'],
        'options_by_channel' => [$second->id => ['reply_settings' => 'following']],
    ])->assertOk()
        ->assertStructuredContentCount(2, 'targets')
        ->assertStructuredContentPaths([
            'targets.0.text' => 'Hello, but for Ada',
            'targets.1.channel_id' => $second->id,
            'targets.1.options' => ['reply_settings' => 'following'],
            'resolved_channels.1.name' => 'Brand on X',
        ]);

    $this->tool(UpdatePost::class, ['post_id' => $post->id, 'channels' => ['@brand']])
        ->assertOk()
        ->assertStructuredContentCount(1, 'targets')
        ->assertStructuredContentPath('targets.0.channel_id', $second->id);

    $this->tool(UpdatePost::class, ['post_id' => $post->id, 'options_by_channel' => [$this->channel->id => ['a' => 1]]])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'validation_failed');
});

it('refuses a change that would leave a scheduled post not fitting, and a stale revision', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);

    $this->tool(UpdatePost::class, ['post_id' => $post->id, 'text' => str_repeat('x', 300)])
        ->assertHasErrors()
        ->assertStructuredContentPaths(['code' => 'preflight_failed', 'issues.0.code' => 'text_too_long']);

    expect($post->fresh()->body)->toBe('Hello world')->and($post->fresh()->status)->toBe(PostStatus::Scheduled);

    $this->tool(UpdatePost::class, ['post_id' => $post->id, 'text' => 'Too late', 'revision' => 0])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'stale_revision');
});

/*
| schedule, reschedule, unschedule, publish
*/
it('schedules a draft, moves it, and takes it off the schedule', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $this->tool(SchedulePost::class, ['post_id' => $post->id, 'at' => '2026-12-01T09:00:00+08:00'])
        ->assertOk()
        ->assertSee('Scheduled for 2026-12-01T09:00:00+08:00')
        ->assertStructuredContentPaths(['status' => 'scheduled', 'scheduled_at' => '2026-12-01T01:00:00+00:00']);

    $this->tool(ReschedulePost::class, ['post_id' => $post->id, 'at' => '2026-12-02T18:30', 'timezone' => 'Asia/Tokyo'])
        ->assertOk()
        ->assertStructuredContentPaths(['status' => 'scheduled', 'scheduled_at' => '2026-12-02T09:30:00+00:00']);

    $this->tool(UnschedulePost::class, ['post_id' => $post->id])
        ->assertOk()
        ->assertSee('Moved back to draft')
        ->assertStructuredContentPaths(['status' => 'draft', 'targets.0.status' => 'draft']);

    // Only a scheduled post can be moved.
    $this->tool(ReschedulePost::class, ['post_id' => $post->id, 'at' => '2026-12-03T09:00:00+08:00'])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'invalid_state');

    expect($this->fake->calls)->toBe([]);
});

it('refuses to schedule a post that does not fit and leaves it a draft', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel], str_repeat('x', 300));

    $this->tool(SchedulePost::class, ['post_id' => $post->id, 'at' => '2026-12-01T09:00:00+08:00'])
        ->assertHasErrors()
        ->assertStructuredContentPaths(['code' => 'preflight_failed', 'issues.0.code' => 'text_too_long']);

    expect($post->fresh()->status)->toBe(PostStatus::Draft);
});

it('publishes a saved post now', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $this->tool(PublishPost::class, ['post_id' => $post->id])
        ->assertOk()
        ->assertStructuredContentPaths(['status' => 'published', 'targets.0.status' => 'published']);

    expect($this->fake->count('publish'))->toBe(1);

    $this->tool(PublishPost::class, ['post_id' => $post->id])->assertHasErrors()->assertStructuredContentPath('code', 'invalid_state');
});

/*
| retry_post
*/
it('shows why a channel failed and retries it without posting twice', function () {
    $this->fake->on('publish', new PermanentError('X refused the request (HTTP 403): duplicate.', 'duplicate_content', 403));

    $post = $this->draft($this->user, $this->team, [$this->channel]);
    $this->tool(PublishPost::class, ['post_id' => $post->id])->assertOk();

    $this->tool(GetPost::class, ['post_id' => $post->id])
        ->assertOk()
        ->assertSee('failed on 1 channel(s)')
        ->assertStructuredContentPaths([
            'status' => 'failed',
            'targets.0.status' => 'failed',
            'targets.0.can_retry' => true,
        ])
        ->assertStructuredContentPath('targets.0.error.message', fn ($message) => is_string($message) && $message !== '')
        ->assertStructuredContentPath('allowed_actions', fn ($actions) => in_array('retry', $actions, true));

    $this->tool(RetryPost::class, ['post_id' => $post->id])
        ->assertOk()
        ->assertSee('Trying again on 1 channel(s)')
        ->assertStructuredContentPaths(['status' => 'published', 'targets.0.status' => 'published']);

    expect($this->fake->count('publish'))->toBe(2)
        ->and($this->target($post)->status)->toBe(PostTargetStatus::Published);

    $this->tool(RetryPost::class, ['post_id' => $post->id])->assertHasErrors()->assertStructuredContentPath('code', 'invalid_state');
    $this->tool(RetryPost::class, ['post_id' => $post->id, 'target_ids' => ['0199c3f2-0000-7000-8000-000000000000']])->assertStructuredContentPath('code', 'not_found');
});

/*
| duplicate, delete
*/
it('duplicates a post as a new draft and deletes a post', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel], text: 'Original');

    $copy = $this->tool(DuplicatePost::class, ['post_id' => $post->id])
        ->assertOk()
        ->assertStructuredContentPaths([
            'status' => 'draft',
            'text' => 'Original',
            'scheduled_at' => null,
            'copied_from' => $post->id,
            'targets.0.channel_id' => $this->channel->id,
        ]);

    $copyId = Post::query()->whereKeyNot($post->id)->sole()->id;
    $copy->assertStructuredContentPath('id', $copyId);

    $this->tool(DeletePost::class, ['post_id' => $post->id])
        ->assertOk()
        ->assertStructuredContentPaths(['id' => $post->id, 'deleted' => true, 'was' => 'scheduled']);

    expect(Post::query()->pluck('id')->all())->toBe([$copyId])
        ->and($this->postsUsed($this->team))->toBe(0)
        ->and(auditEntry('post.deleted')?->actor_id)->toBe($this->user->id);

    $this->tool(DeletePost::class, ['post_id' => $post->id])->assertHasErrors()->assertStructuredContentPath('code', 'not_found');
    $this->tool(GetPost::class, ['post_id' => 'not-an-id'])->assertHasErrors()->assertStructuredContentPath('code', 'not_found');
});

/*
| list_posts
*/
it('lists posts briefly, newest first, with filters and pages', function () {
    $draft = $this->draft($this->user, $this->team, [$this->channel], 'A draft about coffee '.str_repeat('z', 300));
    $early = $this->scheduled($this->user, $this->team, [$this->channel], '+2 days', 'Scheduled for the 20th');
    $late = $this->scheduled($this->user, $this->team, [$this->channel], '+10 days', 'Scheduled for the 28th');

    $this->tool(ListPosts::class)
        ->assertOk()
        ->assertSee('3 post(s).')
        ->assertStructuredContentCount(3, 'data')
        ->assertStructuredContentPaths([
            'timezone' => 'Asia/Kuala_Lumpur',
            'next_cursor' => null,
            'data.0.id' => $late->id,
            'data.0.status' => 'scheduled',
            'data.0.targets.0.channel' => 'Ada on X',
            'data.0.targets.0.status' => 'scheduled',
            'data.0.media_count' => 0,
        ])
        ->assertStructuredContentMissingPath('data.0.allowed_actions');

    $this->tool(ListPosts::class, ['status' => ['draft']])
        ->assertStructuredContentCount(1, 'data')
        ->assertStructuredContentPath('data.0.id', $draft->id)
        // The caption is cut short in a list.
        ->assertStructuredContentPath('data.0.text', fn ($text) => mb_strlen($text) < 260);

    $this->tool(ListPosts::class, ['status' => 'scheduled', 'q' => '28th'])->assertStructuredContentCount(1, 'data')->assertStructuredContentPath('data.0.id', $late->id);
    $this->tool(ListPosts::class, ['from' => '2026-11-20', 'to' => '2026-11-20'])->assertStructuredContentCount(1, 'data')->assertStructuredContentPath('data.0.id', $early->id);
    $this->tool(ListPosts::class, ['channel' => '@ada'])->assertStructuredContentCount(3, 'data');
    $this->tool(ListPosts::class, ['status' => ['nonsense']])->assertHasErrors()->assertStructuredContentPath('code', 'validation_failed');

    $first = $this->tool(ListPosts::class, ['limit' => 2])->assertSee('more with next_cursor')->assertStructuredContentCount(2, 'data');
    $cursor = null;
    $first->assertStructuredContentPath('next_cursor', function ($value) use (&$cursor) {
        $cursor = $value;

        return is_string($value) && $value !== '';
    });

    $this->tool(ListPosts::class, ['limit' => 2, 'cursor' => $cursor])
        ->assertStructuredContentCount(1, 'data')
        ->assertStructuredContentPath('data.0.id', $draft->id);
});
