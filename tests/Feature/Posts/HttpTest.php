<?php

use App\Actions\Engine\SettlePost;
use App\Actions\Posts\SavePost;
use App\Connectors\Exceptions\PermanentError;
use App\Enums\PostStatus;
use App\Enums\TeamRole;
use App\Models\Post;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->workspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X', 'handle' => '@ada']);
    $this->base = '/app/posts';

    $this->actingAs($this->user);
});

/*
| Composer
*/
it('creates a draft and answers with the post and its validation', function () {
    $file = $this->media->add($this->team, alt: 'Library alt');

    $response = $this->postJson($this->base, [
        'text' => 'Hello from the composer',
        'media' => [['media_id' => $file, 'alt_text' => 'A cat']],
        'targets' => [['channel_id' => $this->channel->id]],
    ])->assertCreated();

    $post = Post::query()->sole();

    $response->assertJsonPath('post.id', $post->id)
        ->assertJsonPath('post.status', 'draft')
        ->assertJsonPath('post.status_label', 'Draft')
        ->assertJsonPath('post.held', false)
        ->assertJsonPath('post.text', 'Hello from the composer')
        ->assertJsonPath('post.revision', 1)
        ->assertJsonPath('post.schedule', ['mode' => 'draft', 'at' => null, 'timezone' => null])
        ->assertJsonPath('post.author', ['id' => $this->user->id, 'name' => $this->user->name])
        ->assertJsonPath('post.media.0.media_id', $file)
        ->assertJsonPath('post.media.0.alt_text', 'A cat')
        ->assertJsonPath('post.media.0.file.mime_type', 'image/jpeg')
        ->assertJsonPath('post.media.0.file.url', "https://media.test/{$file}")
        ->assertJsonPath('post.chain', [])
        ->assertJsonPath('post.targets.0.channel_id', $this->channel->id)
        ->assertJsonPath('post.targets.0.channel', ['id' => $this->channel->id, 'platform' => 'x', 'name' => 'Ada on X', 'handle' => '@ada', 'avatar_url' => null, 'status' => 'active'])
        ->assertJsonPath('post.targets.0.status', 'draft')
        ->assertJsonPath('post.targets.0.text', null)
        ->assertJsonPath('post.targets.0.media', null)
        ->assertJsonPath('post.targets.0.hold', null)
        ->assertJsonPath('post.targets.0.error', null)
        ->assertJsonPath('post.can', ['update' => true, 'schedule' => true, 'reschedule' => false, 'publish_now' => true, 'unschedule' => false, 'retry' => false, 'duplicate' => true, 'delete' => true])
        ->assertJsonPath('validation.valid', true)
        ->assertJsonPath('validation.channels.0.limits.text_max', 280);

    // `options` is always an object, also when empty.
    expect($response->getContent())->toContain('"options":{}');
});

it('saves an autosave and reports what does not fit without refusing the draft', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $this->putJson("{$this->base}/{$post->id}", ['text' => str_repeat('x', 300), 'revision' => 1])
        ->assertOk()
        ->assertJsonPath('post.revision', 2)
        ->assertJsonPath('validation.valid', false)
        ->assertJsonPath('validation.issues.0.code', 'text_too_long')
        ->assertJsonPath('validation.issues.0.channel_id', $this->channel->id)
        ->assertJsonPath('validation.issues.0.limit', 280)
        ->assertJsonPath('validation.issues.0.actual', 300)
        ->assertJsonPath('validation.channels.0.issues.0.code', 'text_too_long');

    $this->putJson("{$this->base}/{$post->id}", ['text' => 'Late tab', 'revision' => 1])
        ->assertConflict()
        ->assertJsonPath('code', 'stale_revision')
        ->assertJsonPath('revision', 2);
});

it('refuses a malformed body with field errors', function () {
    $this->postJson($this->base, ['targets' => [['channel_id' => 'nope']], 'media' => [['alt_text' => 'x']], 'timezone' => 'Mars/Olympus'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['targets.0.channel_id', 'media.0.media_id', 'timezone']);

    expect(Post::query()->count())->toBe(0);
});

it('shows a post with its validation, and validates on demand', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel], '');

    $this->getJson("{$this->base}/{$post->id}")
        ->assertOk()
        ->assertJsonPath('post.id', $post->id)
        ->assertJsonPath('validation.valid', false)
        ->assertJsonPath('validation.issues.0.code', 'text_required');

    $this->postJson("{$this->base}/{$post->id}/validate")
        ->assertOk()
        ->assertJsonPath('validation.valid', false)
        ->assertJsonPath('validation.channels.0.channel_id', $this->channel->id)
        ->assertJsonPath('validation.channels.0.limits.media_max', 4);
});

it('gives the composer the channels with their limits, the timezone and the allowance', function () {
    $this->planFor($this->team, ['posts.monthly' => 30, 'connectors.allowed' => '*', 'channels.max' => 10]);
    $this->scheduled($this->user, $this->team, [$this->channel]);
    app()->forgetScopedInstances();

    $this->getJson("{$this->base}/composer")
        ->assertOk()
        ->assertJsonPath('timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('can', ['draft' => true, 'publish' => true])
        ->assertJsonPath('posts_per_month', ['used' => 1, 'allowed' => 30, 'remaining' => 29])
        ->assertJsonPath('max_thread_parts', 25)
        ->assertJsonCount(1, 'channels')
        ->assertJsonPath('channels.0.id', $this->channel->id)
        ->assertJsonPath('channels.0.platform_name', 'X')
        ->assertJsonPath('channels.0.can_publish', true)
        ->assertJsonPath('channels.0.features.thread', true)
        ->assertJsonPath('channels.0.post_types.0', ['key' => 'feed', 'label' => 'Post', 'text_max' => 280, 'count_by' => 'chars', 'text_required' => true, 'media_min' => 0, 'media_max' => 4]);
});

/*
| Actions
*/
it('schedules in the workspace timezone and reports the stored time', function () {
    Queue::fake();
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $this->postJson("{$this->base}/{$post->id}/schedule", ['at' => '2026-12-01T09:00'])
        ->assertOk()
        ->assertJsonPath('post.status', 'scheduled')
        ->assertJsonPath('post.schedule', ['mode' => 'at', 'at' => '2026-12-01T01:00:00+00:00', 'timezone' => 'Asia/Kuala_Lumpur'])
        ->assertJsonPath('post.scheduled_at', '2026-12-01T01:00:00+00:00')
        ->assertJsonPath('post.targets.0.status', 'scheduled')
        ->assertJsonPath('post.targets.0.scheduled_at', '2026-12-01T01:00:00+00:00')
        ->assertJsonPath('post.can.schedule', false)
        ->assertJsonPath('post.can.reschedule', true)
        ->assertJsonPath('post.can.unschedule', true);

    $this->postJson("{$this->base}/{$post->id}/reschedule", ['at' => '2026-12-02T10:30', 'timezone' => 'UTC'])
        ->assertOk()
        ->assertJsonPath('post.scheduled_at', '2026-12-02T10:30:00+00:00')
        ->assertJsonPath('post.schedule.timezone', 'UTC');

    $this->postJson("{$this->base}/{$post->id}/unschedule")
        ->assertOk()
        ->assertJsonPath('post.status', 'draft')
        ->assertJsonPath('post.scheduled_at', null)
        ->assertJsonPath('post.targets.0.status', 'draft');
});

it('answers 422 with the per channel report when the post cannot be scheduled', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel], str_repeat('x', 281));

    $this->postJson("{$this->base}/{$post->id}/schedule", ['at' => '2026-12-01T09:00'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'preflight_failed')
        ->assertJsonPath('message', 'The text is 281 long; the limit is 280.')
        ->assertJsonPath('validation.valid', false)
        ->assertJsonPath('validation.issues.0.code', 'text_too_long')
        ->assertJsonPath('validation.issues.0.target_id', $this->target($post)->id);

    $this->postJson("{$this->base}/{$post->id}/schedule", ['at' => '2026-11-01T09:00'])->assertUnprocessable()->assertJsonValidationErrors(['at']);
    $this->postJson("{$this->base}/{$post->id}/schedule", [])->assertUnprocessable()->assertJsonValidationErrors(['at']);
});

it('answers 402 when the monthly allowance is used up', function () {
    $this->planFor($this->team, ['posts.monthly' => 1, 'connectors.allowed' => '*', 'channels.max' => 10]);
    $this->scheduled($this->user, $this->team, [$this->channel]);

    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $this->postJson("{$this->base}/{$post->id}/schedule", ['at' => '2026-11-25T09:00'])
        ->assertStatus(402)
        ->assertJsonPath('code', 'plan_limit_reached')
        ->assertJsonPath('limit', 'posts_per_month')
        ->assertJsonPath('used', 1)
        ->assertJsonPath('allowed', 1);

    expect($post->fresh()->status)->toBe(PostStatus::Draft);
});

it('publishes now', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $this->postJson("{$this->base}/{$post->id}/publish")
        ->assertOk()
        ->assertJsonPath('post.status', 'published')
        ->assertJsonPath('post.schedule.mode', 'now')
        ->assertJsonPath('post.targets.0.status', 'published')
        ->assertJsonPath('post.targets.0.platform_post_id', 'ext-'.$this->target($post)->id.'-0')
        ->assertJsonPath('post.targets.0.permalink', 'https://fake.example/'.$this->target($post)->id)
        ->assertJsonPath('post.can.update', false)
        ->assertJsonPath('post.can.delete', true);

    // Nothing left to publish: 409.
    $this->postJson("{$this->base}/{$post->id}/publish")->assertConflict()->assertJsonPath('code', 'invalid_state');
});

it('shows a failed target with its error and retries it', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    $this->fake->on('publish', new PermanentError('X refused the request (HTTP 403): duplicate.', 'duplicate_content', 403));
    $this->tick();

    $target = $this->target($post);

    $this->getJson("{$this->base}/{$post->id}")
        ->assertJsonPath('post.status', 'failed')
        ->assertJsonPath('post.can.retry', true)
        ->assertJsonPath('post.targets.0.status', 'failed')
        ->assertJsonPath('post.targets.0.can.retry', true)
        ->assertJsonPath('post.targets.0.error.class', 'user_error')
        ->assertJsonPath('post.targets.0.error.code', 'duplicate_content')
        ->assertJsonPath('post.targets.0.error.message', 'X refused the request (HTTP 403): duplicate.')
        ->assertJsonPath('post.targets.0.error.platform_code', 'duplicate_content');

    $this->postJson("{$this->base}/{$post->id}/targets/{$target->id}/retry")
        ->assertOk()
        ->assertJsonPath('post.status', 'published')
        ->assertJsonPath('post.targets.0.error', null);

    $this->postJson("{$this->base}/{$post->id}/targets/{$target->id}/retry")->assertConflict()->assertJsonPath('code', 'invalid_state');
});

it('shows a held target as scheduled with the reason, and a queued one as scheduled', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);

    $this->channel->markReconnectRequired('token_revoked');

    $this->getJson("{$this->base}/{$post->id}")
        ->assertJsonPath('post.status', 'scheduled')
        ->assertJsonPath('post.held', true)
        ->assertJsonPath('post.targets.0.status', 'scheduled')
        ->assertJsonPath('post.targets.0.held', true)
        ->assertJsonPath('post.targets.0.hold.reason', 'channel_reconnect_required')
        ->assertJsonPath('post.targets.0.hold.message', 'Ada on X needs to be reconnected before we can post to it. This post will go out once it is.')
        ->assertJsonPath('post.targets.0.hold.until', null)
        ->assertJsonPath('post.targets.0.channel.status', 'reconnect_required')
        ->assertJsonPath('post.targets.0.error.class', 'reconnect_required');

    $other = $this->scheduled($this->user, $this->team, [$this->fakeChannel($this->team)]);
    PostTarget::query()->where('post_id', $other->id)->update(['status' => 'queued', 'lease_token' => fake()->uuid(), 'lease_expires_at' => now()->addMinute()]);

    $this->getJson("{$this->base}/{$other->id}")
        ->assertJsonPath('post.targets.0.status', 'scheduled')
        // The dispatcher has it: nothing can be changed now.
        ->assertJsonPath('post.can.update', false)
        ->assertJsonPath('post.can.delete', false)
        ->assertJsonPath('post.can.unschedule', false);
});

it('duplicates and deletes', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);

    $copy = $this->postJson("{$this->base}/{$post->id}/duplicate")
        ->assertCreated()
        ->assertJsonPath('post.status', 'draft')
        ->assertJsonPath('post.text', 'Hello world')
        ->json('post.id');

    expect($copy)->not->toBe($post->id);

    $this->deleteJson("{$this->base}/{$post->id}")->assertNoContent();
    $this->getJson("{$this->base}/{$post->id}")->assertNotFound();

    expect(Post::query()->pluck('id')->all())->toBe([$copy]);
});

it('goes back with a toast for an Inertia form post', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel], str_repeat('x', 281));

    $this->from('/app/plan')
        ->post("{$this->base}/{$post->id}/schedule", ['at' => '2026-12-01T09:00'])
        ->assertRedirect('/app/plan')
        ->assertSessionHasErrors('post');

    app(SavePost::class)->handle($this->user, $this->team, ['text' => 'Short'], $post);

    $this->from('/app/plan')
        ->post("{$this->base}/{$post->id}/schedule", ['at' => '2026-12-01T09:00'])
        ->assertRedirect('/app/plan')
        ->assertSessionHasNoErrors();

    expect($post->fresh()->status)->toBe(PostStatus::Scheduled);
});

/*
| Permissions and isolation over HTTP
*/
it('enforces the roles over HTTP', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $contributor = $this->member($this->team, TeamRole::Contributor);
    $this->actingAs($contributor);

    $this->postJson($this->base, ['text' => 'My own draft'])->assertCreated()->assertJsonPath('post.can.schedule', false)->assertJsonPath('post.can.update', true);
    $this->putJson("{$this->base}/{$post->id}", ['text' => 'Not mine'])->assertForbidden();
    $this->postJson("{$this->base}/{$post->id}/schedule", ['at' => '2026-12-01T09:00'])->assertForbidden();
    $this->postJson("{$this->base}/{$post->id}/publish")->assertForbidden();
    $this->deleteJson("{$this->base}/{$post->id}")->assertForbidden();
    $this->getJson("{$this->base}/{$post->id}")->assertOk()->assertJsonPath('post.can.update', false)->assertJsonPath('post.can.duplicate', true);
    $this->getJson("{$this->base}/composer")->assertJsonPath('can', ['draft' => true, 'publish' => false]);

    $this->actingAs($this->member($this->team, TeamRole::Viewer));

    $this->getJson($this->base)->assertOk();
    $this->postJson($this->base, ['text' => 'x'])->assertForbidden();
    $this->postJson("{$this->base}/{$post->id}/duplicate")->assertForbidden();

    expect($post->fresh()->body)->toBe('Hello world')->and($post->fresh()->status)->toBe(PostStatus::Draft);
});

it('never shows or touches a post of another workspace', function () {
    [$stranger, $otherTeam] = $this->workspace();
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $target = $this->target($post);

    $this->actingAs($stranger);

    // Through their own workspace: the post does not exist there.
    $own = '/app/posts';
    $this->getJson("{$own}/{$post->id}")->assertNotFound();
    $this->putJson("{$own}/{$post->id}", ['text' => 'x'])->assertNotFound();
    $this->postJson("{$own}/{$post->id}/publish")->assertNotFound();
    $this->postJson("{$own}/{$post->id}/unschedule")->assertNotFound();
    $this->postJson("{$own}/{$post->id}/duplicate")->assertNotFound();
    $this->postJson("{$own}/{$post->id}/targets/{$target->id}/retry")->assertNotFound();
    $this->deleteJson("{$own}/{$post->id}")->assertNotFound();
    $this->getJson($own)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("{$own}/calendar?from=2026-11-01&to=2026-11-30")->assertOk()->assertJsonCount(0, 'data');
    // Their workspace cannot use the other one's channel either.
    $this->postJson($own, ['text' => 'x', 'targets' => [['channel_id' => $this->channel->id]]])->assertUnprocessable();

    // Through the other workspace's address: they are not a member.
    $in = "?workspace={$this->team->slug}";
    $this->getJson($this->base.$in)->assertForbidden();
    $this->getJson("{$this->base}/{$post->id}{$in}")->assertForbidden();
    $this->postJson("{$this->base}/{$post->id}/publish{$in}")->assertForbidden();

    expect($post->fresh()->status)->toBe(PostStatus::Scheduled)->and($this->fake->calls)->toBe([]);
});

it('needs a signed-in person', function () {
    auth()->logout();

    $this->getJson($this->base)->assertUnauthorized();
    $this->postJson($this->base, ['text' => 'x'])->assertUnauthorized();
});

/*
| Plan: list and calendar
*/
function planPosts($test): array
{
    Queue::fake();
    $second = $test->fakeChannel($test->team, ['name' => 'Second']);

    $draft = $test->draft($test->user, $test->team, [$test->channel], 'A draft about coffee');
    $soon = $test->scheduled($test->user, $test->team, [$test->channel], '+1 day', 'Scheduled for tomorrow');
    $later = $test->scheduled($test->user, $test->team, [$second], '+10 days', 'Scheduled much later');
    $published = $test->scheduled($test->user, $test->team, [$test->channel, $second], '+1 hour', 'Already out');
    PostTarget::query()->where('post_id', $published->id)->update(['status' => 'published', 'published_at' => now()->subDays(2), 'scheduled_at' => now()->subDays(2), 'due_at' => null]);
    app(SettlePost::class)->handle($published);

    $partial = $test->scheduled($test->user, $test->team, [$test->channel, $second], '+1 hour', 'Half of it failed');
    PostTarget::query()->where('post_id', $partial->id)->where('channel_id', $test->channel->id)->update(['status' => 'published', 'published_at' => now()->subDay(), 'scheduled_at' => now()->subDay(), 'due_at' => null]);
    PostTarget::query()->where('post_id', $partial->id)->where('channel_id', $second->id)->update(['status' => 'failed', 'scheduled_at' => now()->subDay(), 'due_at' => null, 'error_class' => 'user_error', 'error_code' => 'content_rejected', 'error_message' => 'No.']);
    app(SettlePost::class)->handle($partial);

    return compact('draft', 'soon', 'later', 'published', 'partial', 'second');
}

it('lists posts newest first with counts for the status chips', function () {
    $posts = planPosts($this);

    $response = $this->getJson($this->base)->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([
        $posts['later']->id, $posts['soon']->id, $posts['draft']->id, $posts['partial']->id, $posts['published']->id,
    ]);

    $response->assertJsonPath('counts', ['all' => 5, 'draft' => 1, 'scheduled' => 2, 'published' => 2, 'failed' => 1, 'held' => 0])
        ->assertJsonPath('next_cursor', null)
        ->assertJsonPath('timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('data.0.targets.0.channel.name', 'Second');
});

it('filters the list by status, channel, text and dates', function () {
    $posts = planPosts($this);
    $ids = fn (string $query) => collect($this->getJson("{$this->base}?{$query}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    $sorted = fn (Post ...$list) => collect($list)->pluck('id')->sort()->values()->all();

    expect($ids('status=draft'))->toBe($sorted($posts['draft']))
        ->and($ids('status=scheduled'))->toBe($sorted($posts['soon'], $posts['later']))
        // "Failed" and "Published" both include a partly failed post.
        ->and($ids('status=failed'))->toBe($sorted($posts['partial']))
        ->and($ids('status=published'))->toBe($sorted($posts['published'], $posts['partial']))
        ->and($ids('status=draft,failed'))->toBe($sorted($posts['draft'], $posts['partial']))
        ->and($ids('status[]=draft&status[]=failed'))->toBe($sorted($posts['draft'], $posts['partial']))
        ->and($ids("channel={$posts['second']->id}"))->toBe($sorted($posts['later'], $posts['published'], $posts['partial']))
        ->and($ids('q=COFFEE'))->toBe($sorted($posts['draft']))
        ->and($ids('q=100%25'))->toBe([])
        // 19 Nov in Kuala Lumpur: only the post scheduled for tomorrow (02:00 UTC = 10:00 local).
        ->and($ids('from=2026-11-19&to=2026-11-19'))->toBe($sorted($posts['soon']))
        ->and($ids('from=2026-11-19&to=2026-11-19&undated=1'))->toBe($sorted($posts['soon'], $posts['draft']))
        ->and($ids('from=2026-11-16&to=2026-11-17'))->toBe($sorted($posts['published'], $posts['partial']))
        ->and($ids("author={$this->user->id}"))->toHaveCount(5)
        ->and($ids('author=999999'))->toBe([]);

    $this->getJson("{$this->base}?status=scheduled&channel={$posts['second']->id}")
        ->assertJsonPath('counts', ['all' => 3, 'draft' => 0, 'scheduled' => 1, 'published' => 2, 'failed' => 1, 'held' => 0]);

    $this->channel->markReconnectRequired('token_revoked');

    expect($ids('status=held'))->toBe($sorted($posts['soon']));
});

it('pages through the list with a cursor, in both directions', function () {
    $posts = planPosts($this);

    $first = $this->getJson("{$this->base}?limit=2")->assertOk();
    $cursor = $first->json('next_cursor');

    expect(collect($first->json('data'))->pluck('id')->all())->toBe([$posts['later']->id, $posts['soon']->id])->and($cursor)->toBeString();

    $second = $this->getJson("{$this->base}?limit=2&cursor={$cursor}")->assertOk();

    expect(collect($second->json('data'))->pluck('id')->all())->toBe([$posts['draft']->id, $posts['partial']->id])
        ->and($second->json('prev_cursor'))->toBeString();

    $third = $this->getJson("{$this->base}?limit=2&cursor=".$second->json('next_cursor'))->assertOk();

    expect(collect($third->json('data'))->pluck('id')->all())->toBe([$posts['published']->id])->and($third->json('next_cursor'))->toBeNull();

    $ascending = $this->getJson("{$this->base}?order=asc&limit=1")->assertOk();

    expect($ascending->json('data.0.id'))->toBe($posts['published']->id);
});

it('gives the calendar the posts of a range of days in the workspace timezone', function () {
    $posts = planPosts($this);

    // 23:30 on 30 Nov in Kuala Lumpur is 15:30 UTC that day; 00:30 on 1 Dec is 16:30 UTC on 30 Nov.
    $lastOfNovember = $this->scheduled($this->user, $this->team, [$this->channel], text: 'Last of November');
    PostTarget::query()->where('post_id', $lastOfNovember->id)->update(['scheduled_at' => '2026-11-30 15:30:00']);
    app(SettlePost::class)->handle($lastOfNovember);

    $firstOfDecember = $this->scheduled($this->user, $this->team, [$this->channel], text: 'First of December');
    PostTarget::query()->where('post_id', $firstOfDecember->id)->update(['scheduled_at' => '2026-11-30 16:30:00']);
    app(SettlePost::class)->handle($firstOfDecember);

    $response = $this->getJson("{$this->base}/calendar?from=2026-11-16&to=2026-11-30")
        ->assertOk()
        ->assertJsonPath('from', '2026-11-16')
        ->assertJsonPath('to', '2026-11-30')
        ->assertJsonPath('timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('truncated', false);

    $rows = collect($response->json('data'));

    // Oldest first; the draft has no day; 1 December is outside the range.
    expect($rows->pluck('id')->all())->toBe([$posts['published']->id, $posts['partial']->id, $posts['soon']->id, $posts['later']->id, $lastOfNovember->id])
        ->and($rows->pluck('local_date')->all())->toBe(['2026-11-16', '2026-11-17', '2026-11-19', '2026-11-28', '2026-11-30'])
        ->and($rows->last()['local_time'])->toBe('23:30')
        ->and($rows->firstWhere('id', $posts['soon']->id)['local_time'])->toBe('10:00');

    $december = $this->getJson("{$this->base}/calendar?from=2026-12-01&to=2026-12-01")->assertOk();

    expect(collect($december->json('data'))->pluck('id')->all())->toBe([$firstOfDecember->id])
        ->and($december->json('data.0.local_date'))->toBe('2026-12-01')
        ->and($december->json('data.0.local_time'))->toBe('00:30');

    // The same instant is another day in another timezone.
    $utc = $this->getJson("{$this->base}/calendar?from=2026-12-01&to=2026-12-01&timezone=UTC")->assertOk();
    expect($utc->json('data'))->toBe([]);

    // Filters apply to the calendar too.
    $filtered = $this->getJson("{$this->base}/calendar?from=2026-11-16&to=2026-11-30&status=failed")->assertOk();
    expect(collect($filtered->json('data'))->pluck('id')->all())->toBe([$posts['partial']->id]);

    $this->getJson("{$this->base}/calendar?from=2026-11-30&to=2026-11-01")->assertUnprocessable();
    $this->getJson("{$this->base}/calendar?from=2026-01-01&to=2026-12-31")->assertUnprocessable();
    $this->getJson("{$this->base}/calendar")->assertUnprocessable();
});
