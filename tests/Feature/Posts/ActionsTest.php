<?php

use App\Actions\Channels\DisconnectChannel;
use App\Actions\Engine\ClaimDueTargets;
use App\Actions\Posts\DeletePost;
use App\Actions\Posts\DuplicatePost;
use App\Actions\Posts\PublishPostNow;
use App\Actions\Posts\ReschedulePost;
use App\Actions\Posts\RetryTarget;
use App\Actions\Posts\SavePost;
use App\Actions\Posts\SchedulePost;
use App\Actions\Posts\UnschedulePost;
use App\Connectors\Exceptions\PermanentError;
use App\Enums\ChannelStatus;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Enums\TeamRole;
use App\Events\Posts\PostDeleted;
use App\Events\Posts\PostScheduled;
use App\Exceptions\Posts\ChannelNeedsReconnect;
use App\Exceptions\Posts\InvalidPostState;
use App\Exceptions\Posts\PostValidationFailed;
use App\Exceptions\Posts\StaleRevision;
use App\Jobs\PublishTargetJob;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

beforeEach(function () {
    $this->freezeSecond();
    [$this->owner, $this->team] = $this->workspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);

    $this->editor = $this->member($this->team, TeamRole::Editor);
    $this->contributor = $this->member($this->team, TeamRole::Contributor);
    $this->viewer = $this->member($this->team, TeamRole::Viewer);
});

/*
| Saving drafts
*/
it('saves a draft with its channels, media, thread parts and overrides', function () {
    $file = $this->media->add($this->team);
    $own = $this->media->add($this->team);
    $second = $this->fakeChannel($this->team);

    $post = app(SavePost::class)->handle($this->owner, $this->team, [
        'text' => 'Base caption',
        'media' => [['media_id' => $file, 'alt_text' => 'A cat']],
        'chain' => [['text' => 'Part two', 'media' => [['media_id' => $own]]]],
        'after_publish' => ['first_comment' => ['text' => 'Link in bio'], 'delete_after' => ['days' => 7]],
        'targets' => [
            ['channel_id' => $this->channel->id],
            ['channel_id' => $second->id, 'text' => 'Own caption', 'media' => [['media_id' => $own, 'alt_text' => 'Own']], 'options' => ['visibility' => 'unlisted']],
        ],
    ]);

    expect($post->status)->toBe(PostStatus::Draft)
        ->and($post->author_id)->toBe($this->owner->id)
        ->and($post->body)->toBe('Base caption')
        ->and($post->revision)->toBe(1)
        ->and($post->chain())->toBe([['text' => 'Part two']])
        // Stored for later; nothing runs these yet.
        ->and($post->options['after_publish'])->toBe(['first_comment' => ['text' => 'Link in bio'], 'delete_after' => ['days' => 7]])
        ->and($post->targets)->toHaveCount(2);

    $override = $this->target($post, $second);

    expect($override->body_override)->toBe('Own caption')
        ->and($override->has_media_override)->toBeTrue()
        ->and($override->options)->toBe(['visibility' => 'unlisted'])
        ->and($override->platform)->toBe('x')
        ->and($override->post_type)->toBe('feed')
        ->and($this->target($post, $this->channel)->has_media_override)->toBeFalse();

    $rows = PostMedia::query()->where('post_id', $post->id)->orderBy('part')->get();

    expect($rows->where('post_target_id', null)->where('part', 0)->sole()->alt_text)->toBe('A cat')
        ->and($rows->where('post_target_id', null)->where('part', 1)->sole()->media_id)->toBe($own)
        ->and($rows->where('post_target_id', $override->id)->sole()->media_id)->toBe($own);
});

it('saves a draft whatever is wrong with its content', function () {
    $post = app(SavePost::class)->handle($this->owner, $this->team, ['text' => str_repeat('x', 5000), 'targets' => [['channel_id' => $this->channel->id]]]);

    expect($post->status)->toBe(PostStatus::Draft);
});

it('changes only what an autosave sends', function () {
    $post = $this->draft($this->owner, $this->team, [$this->channel], 'First');

    $post = app(SavePost::class)->handle($this->owner, $this->team, ['text' => 'Second'], $post);

    expect($post->body)->toBe('Second')->and($post->targets)->toHaveCount(1)->and($post->revision)->toBe(2);

    $post = app(SavePost::class)->handle($this->owner, $this->team, ['targets' => []], $post);

    expect($post->body)->toBe('Second')->and($post->targets)->toHaveCount(0);
});

it('refuses a save that was made from an older revision', function () {
    $post = $this->draft($this->owner, $this->team, [$this->channel]);

    app(SavePost::class)->handle($this->owner, $this->team, ['text' => 'Tab one', 'revision' => 1], $post);

    expect(fn () => app(SavePost::class)->handle($this->owner, $this->team, ['text' => 'Tab two', 'revision' => 1], $post))
        ->toThrow(StaleRevision::class);

    expect($post->fresh()->body)->toBe('Tab one');
});

it('refuses media and channels that are not in the workspace', function () {
    [, $otherTeam] = $this->workspace();
    $foreignFile = $this->media->add($otherTeam);
    $foreignChannel = $this->fakeChannel($otherTeam);

    expect(fn () => app(SavePost::class)->handle($this->owner, $this->team, ['media' => [['media_id' => $foreignFile]]]))
        ->toThrow(ValidationException::class);

    expect(fn () => app(SavePost::class)->handle($this->owner, $this->team, ['targets' => [['channel_id' => $foreignChannel->id]]]))
        ->toThrow(ValidationException::class);

    expect(Post::query()->count())->toBe(0);
});

it('takes a failed target back to draft when the post is edited (fix in composer)', function () {
    $post = $this->scheduled($this->owner, $this->team, [$this->channel]);
    $this->makeDue($post);
    $this->fake->on('publish', new PermanentError('X refused the request: too long.'));
    $this->tick();

    expect($post->fresh()->status)->toBe(PostStatus::Failed);

    $post = app(SavePost::class)->handle($this->owner, $this->team, ['text' => 'Shorter'], $post->fresh());

    expect($post->status)->toBe(PostStatus::Draft)
        ->and($this->target($post)->status)->toBe(PostTargetStatus::Draft)
        ->and($this->target($post)->error_class)->toBeNull();
});

it('refuses an edit that would leave a scheduled post unable to go out', function () {
    $post = $this->scheduled($this->owner, $this->team, [$this->channel]);

    expect(fn () => app(SavePost::class)->handle($this->owner, $this->team, ['text' => str_repeat('x', 281)], $post))
        ->toThrow(PostValidationFailed::class);

    expect($post->fresh()->body)->toBe('Hello world');

    // An edit that still fits is saved and the post stays scheduled.
    $post = app(SavePost::class)->handle($this->owner, $this->team, ['text' => 'Still fine'], $post->fresh());

    expect($post->body)->toBe('Still fine')->and($post->status)->toBe(PostStatus::Scheduled);
});

it('never changes or removes a target that went out', function () {
    $second = $this->fakeChannel($this->team);
    $post = $this->scheduled($this->owner, $this->team, [$this->channel, $second]);
    PostTarget::query()->where('post_id', $post->id)->where('channel_id', $second->id)->update(['due_at' => now()->addDay()]);
    PostTarget::query()->where('post_id', $post->id)->where('channel_id', $this->channel->id)->update(['due_at' => now()->subSecond()]);
    $this->tick();

    expect($this->target($post, $this->channel)->status)->toBe(PostTargetStatus::Published);

    $post = app(SavePost::class)->handle($this->owner, $this->team, ['targets' => [['channel_id' => $second->id, 'text' => 'Changed']]], $post->fresh());

    expect($post->targets)->toHaveCount(2)
        ->and($this->target($post, $this->channel)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($post, $second)->body_override)->toBe('Changed');
});

it('cannot be saved, moved or deleted while it is being published', function () {
    $post = $this->scheduled($this->owner, $this->team, [$this->channel]);
    $this->makeDue($post);
    app(ClaimDueTargets::class)->handle();

    expect(fn () => app(SavePost::class)->handle($this->owner, $this->team, ['text' => 'Late edit'], $post))->toThrow(InvalidPostState::class)
        ->and(fn () => app(UnschedulePost::class)->handle($this->owner, $post))->toThrow(InvalidPostState::class)
        ->and(fn () => app(ReschedulePost::class)->handle($this->owner, $post, now()->addDay()->toIso8601String()))->toThrow(InvalidPostState::class)
        ->and(fn () => app(DeletePost::class)->handle($this->owner, $post))->toThrow(InvalidPostState::class);

    expect($post->fresh()->body)->toBe('Hello world')->and($post->fresh()->trashed())->toBeFalse();
});

/*
| Scheduling, publishing now, retry
*/
it('schedules a draft and records it', function () {
    Event::fake([PostScheduled::class]);

    $post = $this->draft($this->owner, $this->team, [$this->channel]);
    $post = app(SchedulePost::class)->handle($this->editor, $post, now()->addDay()->toIso8601String());

    expect($post->status)->toBe(PostStatus::Scheduled)
        ->and($this->target($post)->status)->toBe(PostTargetStatus::Scheduled)
        ->and($this->target($post)->due_at->equalTo(now()->addDay()))->toBeTrue();

    $entry = auditEntry('post.scheduled');

    expect($entry->subject_id)->toBe($post->id)->and($entry->actor_id)->toBe($this->editor->id)->and($entry->team_id)->toBe($this->team->id);

    Event::assertDispatched(PostScheduled::class, 1);
});

it('does not schedule a post that does not fit a channel, and says why', function () {
    $post = $this->draft($this->owner, $this->team, [$this->channel], str_repeat('x', 281));

    try {
        app(SchedulePost::class)->handle($this->owner, $post, now()->addDay()->toIso8601String());
        $this->fail('Expected the validation to refuse it.');
    } catch (PostValidationFailed $e) {
        expect($e->report->errors())->toHaveCount(1)
            ->and($e->report->errors()[0]['code'])->toBe('text_too_long')
            ->and($e->report->errors()[0]['channel_id'])->toBe($this->channel->id)
            ->and($e->report->errors()[0]['limit'])->toBe(280)
            ->and($e->report->errors()[0]['actual'])->toBe(281);
    }

    expect($post->fresh()->status)->toBe(PostStatus::Draft)->and($post->fresh()->body)->toHaveLength(281);
});

it('needs at least one channel to schedule', function () {
    $post = app(SavePost::class)->handle($this->owner, $this->team, ['text' => 'No channel']);

    expect(fn () => app(SchedulePost::class)->handle($this->owner, $post, now()->addDay()->toIso8601String()))->toThrow(InvalidPostState::class);
});

it('publishes now through the same path, straight away', function () {
    $post = $this->draft($this->owner, $this->team, [$this->channel]);

    // The test queue runs jobs in line, like a worker picking it up at once.
    $post = app(PublishPostNow::class)->handle($this->owner, $post);

    expect($post->status)->toBe(PostStatus::Published)
        ->and($post->schedule_mode)->toBe('now')
        ->and($this->fake->calls)->toBe(['publish']);
});

it('publishes a scheduled post now when asked', function () {
    $post = $this->scheduled($this->owner, $this->team, [$this->channel], '+3 days');

    $post = app(PublishPostNow::class)->handle($this->owner, $post);

    expect($post->status)->toBe(PostStatus::Published);
});

it('only queues the job for publish now; the request does not wait for the platform', function () {
    Queue::fake();

    $post = app(PublishPostNow::class)->handle($this->owner, $this->draft($this->owner, $this->team, [$this->channel]));

    expect($post->status)->toBe(PostStatus::Scheduled)->and($this->target($post)->status)->toBe(PostTargetStatus::Queued);

    Queue::assertPushed(PublishTargetJob::class, 1);
});

it('retries only a failed target, and not while its channel still needs a reconnect', function () {
    $post = $this->scheduled($this->owner, $this->team, [$this->channel]);

    expect(fn () => app(RetryTarget::class)->handle($this->owner, $post, $this->target($post)))->toThrow(InvalidPostState::class);

    $this->makeDue($post);
    $this->fake->on('publish', new PermanentError('X refused the request.'));
    $this->tick();

    $this->channel->fresh()->forceFill(['status' => ChannelStatus::ReconnectRequired])->save();

    expect(fn () => app(RetryTarget::class)->handle($this->owner, $post, $this->target($post)))->toThrow(ChannelNeedsReconnect::class);

    $this->channel->fresh()->forceFill(['status' => ChannelStatus::Active])->save();

    app(RetryTarget::class)->handle($this->owner, $post, $this->target($post));

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($post)->attempts)->toBe(0)
        ->and($post->fresh()->status)->toBe(PostStatus::Published);
});

/*
| Duplicate and delete
*/
it('duplicates a post as a new draft of the person who asked', function () {
    $file = $this->media->add($this->team);
    $gone = $this->fakeChannel($this->team);

    $post = $this->scheduled($this->owner, $this->team, [$this->channel, $gone], extra: [
        'media' => [['media_id' => $file, 'alt_text' => 'A cat']],
        'chain' => [['text' => 'Two']],
        'after_publish' => ['first_comment' => ['text' => 'Hi']],
    ]);

    app(DisconnectChannel::class)->handle($gone);

    $copy = app(DuplicatePost::class)->handle($this->contributor, $post->fresh());

    expect($copy->id)->not->toBe($post->id)
        ->and($copy->status)->toBe(PostStatus::Draft)
        ->and($copy->author_id)->toBe($this->contributor->id)
        ->and($copy->body)->toBe('Hello world')
        ->and($copy->scheduled_at)->toBeNull()
        ->and($copy->chain())->toBe([['text' => 'Two']])
        ->and($copy->options)->not->toHaveKey('after_publish')
        // The disconnected channel is left out.
        ->and($copy->targets()->pluck('channel_id')->all())->toBe([$this->channel->id])
        ->and($copy->targets()->sole()->status)->toBe(PostTargetStatus::Draft)
        ->and($copy->media()->sole()->alt_text)->toBe('A cat');
});

it('deletes a post from Zenister and records it', function () {
    Event::fake([PostDeleted::class]);

    $post = $this->scheduled($this->owner, $this->team, [$this->channel]);

    app(DeletePost::class)->handle($this->editor, $post);

    expect(Post::query()->find($post->id))->toBeNull()
        ->and(Post::withTrashed()->find($post->id)->trashed())->toBeTrue()
        ->and(auditEntry('post.deleted')->changes['status'])->toBe('scheduled')
        ->and(auditEntry('post.deleted')->actor_id)->toBe($this->editor->id);

    Event::assertDispatched(PostDeleted::class, 1);

    // Nothing of it is ever published.
    $this->travel(2)->hours();
    expect($this->tick())->toBe(0);
});

/*
| Permissions (the product spec section 6)
*/
it('lets a contributor write, edit, duplicate and delete only their own drafts', function () {
    $mine = $this->draft($this->contributor, $this->team, [$this->channel], 'Mine');
    $theirs = $this->draft($this->owner, $this->team, [$this->channel], 'Theirs');

    expect(app(SavePost::class)->handle($this->contributor, $this->team, ['text' => 'Mine, edited'], $mine)->body)->toBe('Mine, edited');

    expect(fn () => app(SavePost::class)->handle($this->contributor, $this->team, ['text' => 'Hijacked'], $theirs))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeletePost::class)->handle($this->contributor, $theirs))->toThrow(AuthorizationException::class);

    // Duplicating someone else's post is allowed: the copy is theirs.
    expect(app(DuplicatePost::class)->handle($this->contributor, $theirs)->author_id)->toBe($this->contributor->id);

    app(DeletePost::class)->handle($this->contributor, $mine->fresh());

    expect(Post::query()->find($mine->id))->toBeNull()->and($theirs->fresh()->body)->toBe('Theirs');
});

it('does not let a contributor schedule, publish, move, retry or add after-publish actions', function () {
    $mine = $this->draft($this->contributor, $this->team, [$this->channel]);
    $scheduled = $this->scheduled($this->owner, $this->team, [$this->channel]);

    expect(fn () => app(SchedulePost::class)->handle($this->contributor, $mine, now()->addDay()->toIso8601String()))->toThrow(AuthorizationException::class)
        ->and(fn () => app(PublishPostNow::class)->handle($this->contributor, $mine))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ReschedulePost::class)->handle($this->contributor, $scheduled, now()->addDays(2)->toIso8601String()))->toThrow(AuthorizationException::class)
        ->and(fn () => app(UnschedulePost::class)->handle($this->contributor, $scheduled))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeletePost::class)->handle($this->contributor, $scheduled))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SavePost::class)->handle($this->contributor, $this->team, ['after_publish' => ['first_comment' => ['text' => 'x']]], $mine))->toThrow(AuthorizationException::class);

    expect($mine->fresh()->status)->toBe(PostStatus::Draft)->and($this->fake->calls)->toBe([]);
});

it('does not let a contributor edit their own post once it is scheduled', function () {
    $mine = $this->draft($this->contributor, $this->team, [$this->channel]);
    app(SchedulePost::class)->handle($this->editor, $mine, now()->addDay()->toIso8601String());

    expect(fn () => app(SavePost::class)->handle($this->contributor, $this->team, ['text' => 'Changed after approval'], $mine->fresh()))
        ->toThrow(AuthorizationException::class);
});

it('lets an editor manage any draft and everything that is scheduled', function () {
    $theirs = $this->draft($this->contributor, $this->team, [$this->channel], 'Theirs');

    expect(app(SavePost::class)->handle($this->editor, $this->team, ['text' => 'Edited by an editor'], $theirs)->body)->toBe('Edited by an editor');

    $post = app(SchedulePost::class)->handle($this->editor, $theirs->fresh(), now()->addDay()->toIso8601String());
    $post = app(ReschedulePost::class)->handle($this->editor, $post, now()->addDays(2)->toIso8601String());
    $post = app(UnschedulePost::class)->handle($this->editor, $post);

    expect($post->status)->toBe(PostStatus::Draft);

    app(DeletePost::class)->handle($this->editor, $post);

    expect(Post::query()->find($post->id))->toBeNull();
});

it('lets a viewer change nothing', function () {
    $post = $this->draft($this->owner, $this->team, [$this->channel]);

    expect(fn () => app(SavePost::class)->handle($this->viewer, $this->team, ['text' => 'x']))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SavePost::class)->handle($this->viewer, $this->team, ['text' => 'x'], $post))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DuplicatePost::class)->handle($this->viewer, $post))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeletePost::class)->handle($this->viewer, $post))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SchedulePost::class)->handle($this->viewer, $post, now()->addDay()->toIso8601String()))->toThrow(AuthorizationException::class);
});

/*
| One workspace can never reach another's posts
*/
it('refuses every action on a post of a workspace the person does not belong to', function () {
    [$stranger, $otherTeam] = $this->workspace();

    $post = $this->scheduled($this->owner, $this->team, [$this->channel]);
    $draft = $this->draft($this->owner, $this->team, [$this->channel]);

    expect(fn () => app(SavePost::class)->handle($stranger, $this->team, ['text' => 'x'], $draft))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SavePost::class)->handle($stranger, $this->team, ['text' => 'x']))->toThrow(AuthorizationException::class)
        // Their own workspace, someone else's post: still refused.
        ->and(fn () => app(SavePost::class)->handle($stranger, $otherTeam, ['text' => 'x'], $draft))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SchedulePost::class)->handle($stranger, $draft, now()->addDay()->toIso8601String()))->toThrow(AuthorizationException::class)
        ->and(fn () => app(PublishPostNow::class)->handle($stranger, $draft))->toThrow(AuthorizationException::class)
        ->and(fn () => app(UnschedulePost::class)->handle($stranger, $post))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DuplicatePost::class)->handle($stranger, $post))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeletePost::class)->handle($stranger, $post))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RetryTarget::class)->handle($stranger, $post, $this->target($post)))->toThrow(AuthorizationException::class);

    expect($draft->fresh()->body)->toBe('Hello world')
        ->and($post->fresh()->status)->toBe(PostStatus::Scheduled)
        ->and(Post::query()->where('team_id', $otherTeam->id)->count())->toBe(0);
});
