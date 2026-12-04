<?php

use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use App\Enums\PostTargetStatus;
use App\Enums\TeamRole;
use App\Flows\RunStatus;
use App\Models\FlowRun;
use App\Models\Post;
use App\Models\PostTarget;
use App\Notifications\Posts\AfterPublishFailedNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Flows\Support\BuildsFlows;

uses(BuildsFlows::class);

/*
| How the composer's "after it is published" went, on the post: what each
| channel shows, who hears about a failure, and "Try again".
*/
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    $this->fakeDns();

    [$this->user, $this->team] = $this->workspace();
    $this->commentingPlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
});

/** Publish a post with after-publish actions on the test channel through the real engine. */
function publishedWithWishes($test, array $afterPublish, string $text = 'Hello world', ?array $channels = null): PostTarget
{
    $post = $test->scheduled($test->user, $test->team, $channels ?? [$test->channel], '+1 hour', $text, ['after_publish' => $afterPublish]);
    $test->makeDue($post);
    $test->tick();

    return $test->target($post, $test->channel)->refresh();
}

/** The post as the composer and Plan get it. */
function shownPost($test, string $postId, $as = null): array
{
    return $test->actingAs($as ?? $test->user)->getJson("/app/posts/{$postId}")->assertOk()->json('post');
}

function retryAfterPublishUrl($test, PostTarget $target, string $runId): string
{
    return "/app/posts/{$target->post_id}/targets/{$target->id}/after-publish/{$runId}/retry";
}

it('shows how each action went on its channel, in the order they happen', function () {
    $target = publishedWithWishes($this, [
        'delete_after' => ['days' => 2],
        'repost_after_hours' => 24,
        'first_comment' => ['text' => 'More at acme.io'],
    ]);

    $outcomes = shownPost($this, $target->post_id)['targets'][0]['after_publish'];

    expect(array_column($outcomes, 'action'))->toBe(['first_comment', 'repost', 'delete'])
        ->and(array_column($outcomes, 'label'))->toBe(['First comment', 'Post again', 'Delete later'])
        ->and(array_column($outcomes, 'status'))->toBe(['done', 'waiting', 'waiting'])
        ->and($outcomes[0]['message'])->toBeNull()
        ->and($outcomes[0]['until'])->toBeNull()
        ->and($outcomes[0]['finished_at'])->not->toBeNull()
        ->and(CarbonImmutable::parse($outcomes[1]['until'])->equalTo($target->published_at->addHours(24)))->toBeTrue()
        ->and(CarbonImmutable::parse($outcomes[2]['until'])->equalTo($target->published_at->addHours(48)))->toBeTrue()
        ->and(array_column(array_column($outcomes, 'can'), 'retry'))->toBe([false, false, false]);

    // The list and the calendar carry the same.
    $listed = $this->getJson('/app/posts')->assertOk()->json('data.0.targets.0.after_publish');

    expect(array_column($listed, 'status'))->toBe(['done', 'waiting', 'waiting']);
});

it('shows nothing for a post that asked for nothing, or that has not gone out', function () {
    $plain = $this->scheduled($this->user, $this->team, [$this->channel], '+1 hour', 'Plain');
    $this->makeDue($plain);
    $this->tick();

    $waiting = $this->scheduled($this->user, $this->team, [$this->channel], '+2 hours', 'Later', ['after_publish' => ['first_comment' => ['text' => 'First!']]]);

    expect(shownPost($this, $plain->id)['targets'][0]['after_publish'])->toBe([])
        ->and(shownPost($this, $waiting->id)['targets'][0]['after_publish'])->toBe([]);
});

it('says why an action failed, and lets who may publish try it again', function () {
    $this->platform->commentError = new ConnectorException(ErrorKind::Permanent, 'X refused the comment: duplicate content.');

    $target = publishedWithWishes($this, ['first_comment' => ['text' => 'First!']]);
    $outcome = shownPost($this, $target->post_id)['targets'][0]['after_publish'][0];

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($outcome)->toMatchArray([
            'action' => 'first_comment',
            'status' => 'failed',
            'message' => 'X refused the comment: duplicate content.',
            'until' => null,
            'can' => ['retry' => true],
        ]);

    // A viewer sees the failure, without the button.
    $viewer = $this->member($this->team, TeamRole::Viewer);

    expect(shownPost($this, $target->post_id, $viewer)['targets'][0]['after_publish'][0])
        ->toMatchArray(['status' => 'failed', 'can' => ['retry' => false]]);
});

it('says why an action was not tried on a channel that cannot do it', function () {
    // The plain scripted platform cannot comment.
    $this->fakePlatform();

    $target = publishedWithWishes($this, ['first_comment' => ['text' => 'First!']]);

    expect(shownPost($this, $target->post_id)['targets'][0]['after_publish'][0])->toMatchArray([
        'status' => 'skipped',
        'message' => 'Zenister cannot add a first comment on X.',
        'can' => ['retry' => false],
    ]);

    // Nothing failed, so nobody is told.
    expect($this->user->notifications()->count())->toBe(0);
});

it('shows a comment that waits to be tried again, with what the platform said', function () {
    $this->platform->commentError = new ConnectorException(ErrorKind::RateLimited, 'X is limiting requests.');

    $target = publishedWithWishes($this, ['first_comment' => ['text' => 'First!']]);
    $outcome = shownPost($this, $target->post_id)['targets'][0]['after_publish'][0];

    expect($outcome['status'])->toBe('waiting')
        ->and($outcome['message'])->toBe('X is limiting requests.')
        ->and($outcome['until'])->not->toBeNull()
        ->and($this->user->notifications()->count())->toBe(0);
});

it('tells the post\'s author in the app when an action fails', function () {
    $editor = $this->member($this->team, TeamRole::Editor);
    $this->platform->commentError = new ConnectorException(ErrorKind::Permanent, 'X refused the comment: duplicate content.');

    $target = publishedWithWishes($this, ['first_comment' => ['text' => 'First!'], 'delete_after' => ['days' => 2]]);
    $run = FlowRun::query()->where('status', RunStatus::Failed->value)->sole();

    $notification = $this->user->notifications()->sole();

    expect($notification->type)->toBe(AfterPublishFailedNotification::class)
        ->and($notification->data)->toMatchArray([
            'kind' => 'after_publish_failed',
            'team_id' => $this->team->id,
            'post_id' => $target->post_id,
            'target_id' => $target->id,
            'channel_name' => 'Ada on X',
            'run_id' => $run->id,
            'action' => 'first_comment',
            'title' => 'First comment on Ada on X did not go through',
            'message' => 'X refused the comment: duplicate content.',
        ])
        ->and($notification->data['url'])->toContain("/app/posts/{$target->post_id}/edit")
        // In the app only, and only for the author.
        ->and((new AfterPublishFailedNotification($target->post, $target, $run))->via($this->user))->toBe(['database'])
        ->and($editor->notifications()->count())->toBe(0);
});

it('tries a failed action again from the post, once, and says so when it fails again', function () {
    $this->platform->commentError = new ConnectorException(ErrorKind::Permanent, 'X refused the comment.');

    $target = publishedWithWishes($this, ['first_comment' => ['text' => 'First!']]);
    $run = FlowRun::query()->sole();

    // Still refused: the same run fails again, and the author hears of it again.
    $again = $this->actingAs($this->user)->postJson(retryAfterPublishUrl($this, $target, $run->id))->assertOk()->json('post.targets.0.after_publish.0');

    expect($again['status'])->toBe('failed')
        ->and($run->fresh()->retries)->toBe(1)
        ->and($this->user->notifications()->count())->toBe(2);

    // An editor may try too; this time the platform takes it.
    $this->platform->commentError = null;
    $editor = $this->member($this->team, TeamRole::Editor);

    $done = $this->actingAs($editor)->postJson(retryAfterPublishUrl($this, $target, $run->id))->assertOk()->json('post.targets.0.after_publish.0');

    expect($done)->toMatchArray(['id' => $run->id, 'status' => 'done', 'message' => null, 'can' => ['retry' => false]])
        ->and($this->platform->comments)->toBe([['post' => $target->external_id, 'text' => 'First!']])
        ->and(FlowRun::query()->count())->toBe(1)
        ->and(auditEntry('flow.run_retried'))->not->toBeNull();

    // Nothing left to try again.
    $this->actingAs($this->user)->postJson(retryAfterPublishUrl($this, $target, $run->id))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['run' => 'Only a run that failed can be retried.']);

    expect($this->platform->comments)->toHaveCount(1);
});

it('refuses "Try again" to who may not publish, and for a run that is not this channel\'s', function () {
    $this->platform->commentError = new ConnectorException(ErrorKind::Permanent, 'X refused the comment.');

    $second = $this->fakeChannel($this->team, ['name' => 'Second']);
    $target = publishedWithWishes($this, ['first_comment' => ['text' => 'First!']], channels: [$this->channel, $second]);
    $other = PostTarget::query()->where('post_id', $target->post_id)->where('channel_id', $second->id)->sole();

    $run = FlowRun::query()->where('trigger_key', "after_publish:{$target->id}:first_comment")->sole();

    $this->actingAs($this->member($this->team, TeamRole::Contributor))
        ->postJson(retryAfterPublishUrl($this, $target, $run->id))
        ->assertForbidden();

    // The run of one channel under the address of another, and a run that does not exist.
    $this->actingAs($this->user)->postJson(retryAfterPublishUrl($this, $other, $run->id))->assertNotFound();
    $this->actingAs($this->user)->postJson(retryAfterPublishUrl($this, $target, '00000000-0000-4000-8000-000000000000'))->assertNotFound();

    // Another workspace cannot reach it at all.
    [$stranger, $elsewhere] = $this->workspace();

    $this->actingAs($stranger)
        ->postJson("/app/posts/{$target->post_id}/targets/{$target->id}/after-publish/{$run->id}/retry")
        ->assertNotFound();

    expect($run->fresh()->status)->toBe(RunStatus::Failed)
        ->and($run->fresh()->retries)->toBe(0)
        ->and(Post::query()->count())->toBe(1);
});

it('does not let a run of a flow somebody made be retried through a post', function () {
    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => ['channel_ids' => []]], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'From a flow']],
    ]);

    $this->platform->commentError = new ConnectorException(ErrorKind::Permanent, 'X refused the comment.');

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    $this->tick();

    $run = $this->onlyRun($flow);
    $target = $this->target($post);

    expect($run->status)->toBe(RunStatus::Failed)
        // A flow's own failure is the flow's business: the post shows nothing and its author gets no post notification.
        ->and(shownPost($this, $post->id)['targets'][0]['after_publish'])->toBe([])
        ->and($this->user->notifications()->where('type', AfterPublishFailedNotification::class)->count())->toBe(0);

    $this->actingAs($this->user)->postJson(retryAfterPublishUrl($this, $target, $run->id))->assertNotFound();
});
