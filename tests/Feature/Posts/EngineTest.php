<?php

use App\Actions\Engine\ClaimDueTargets;
use App\Actions\Engine\PublishTarget;
use App\Actions\Posts\RetryTarget;
use App\Actions\Posts\SchedulePost;
use App\Connectors\Exceptions\AppCredentialsError;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Enums\ChannelStatus;
use App\Enums\HoldReason;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Enums\PublishErrorClass;
use App\Events\Posts\PostFailed;
use App\Events\Posts\PostPartiallyPublished;
use App\Events\Posts\PostPublished;
use App\Events\Posts\PostTargetFailed;
use App\Events\Posts\PostTargetHeld;
use App\Events\Posts\PostTargetPublished;
use App\Jobs\DispatchChannelTargetsJob;
use App\Jobs\PublishTargetJob;
use App\Models\PostTarget;
use App\Models\PublishAttempt;
use App\Models\PublishStep;
use App\Posts\PublishingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    config(['publishing.jitter' => 0]);
});

/*
| Dispatcher
*/
it('runs the dispatcher every minute', function () {
    $event = collect(Schedule::events())->first(fn ($event) => str_contains((string) $event->command, 'posts:dispatch'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('* * * * *');
});

it('queues one job per due target and leaves the rest alone', function () {
    Queue::fake();

    $due = $this->scheduled($this->user, $this->team, [$this->channel]);
    $later = $this->scheduled($this->user, $this->team, [$this->channel], '+2 days');
    $this->makeDue($due);
    PostTarget::query()->where('post_id', $later->id)->update(['due_at' => now()->addDays(2)]);

    $this->artisan('posts:dispatch')->assertSuccessful();

    $target = $this->target($due);

    // Each platform has a queue of its own, so a slow one never holds up the rest.
    Queue::assertPushedOn("publish-{$this->channel->platform}", PublishTargetJob::class);
    Queue::assertPushed(PublishTargetJob::class, 1);
    Queue::assertPushed(PublishTargetJob::class, fn (PublishTargetJob $job) => $job->targetId === $target->id && $job->leaseToken === $target->lease_token);

    expect($target->status)->toBe(PostTargetStatus::Queued)
        ->and($target->lease_expires_at->isFuture())->toBeTrue()
        ->and($this->target($later)->status)->toBe(PostTargetStatus::Scheduled);
});

/*
| Happy path
*/
it('publishes a due target and settles the post', function () {
    Event::fake([PostTargetPublished::class, PostPublished::class]);

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    expect($this->tick())->toBe(1);

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->external_id)->toBe("ext-{$target->id}-0")
        ->and($target->external_url)->toBe("https://fake.example/{$target->id}")
        ->and($target->published_at)->not->toBeNull()
        ->and($target->lease_token)->toBeNull()
        ->and($target->due_at)->toBeNull()
        ->and($post->fresh()->status)->toBe(PostStatus::Published)
        ->and($post->fresh()->published_at)->not->toBeNull()
        ->and($this->fake->calls)->toBe(['publish'])
        ->and($this->channel->fresh()->last_published_at)->not->toBeNull();

    $attempt = PublishAttempt::query()->where('post_target_id', $target->id)->sole();

    expect($attempt->outcome)->toBe('published')->and($attempt->trigger)->toBe('schedule')->and($attempt->attempt_no)->toBe(1);

    Event::assertDispatched(PostTargetPublished::class, 1);
    Event::assertDispatched(PostPublished::class, 1);

    expect(auditEntry('post.published')->subject_id)->toBe($post->id);

    // Nothing is left to do: another tick claims nothing and posts nothing.
    expect($this->tick())->toBe(0)->and($this->fake->calls)->toBe(['publish']);
});

it('passes the target id as the idempotency key and the channel text override', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel], 'Base text', [
        'targets' => [['channel_id' => $this->channel->id, 'text' => 'Only for X', 'options' => ['reply_settings' => 'following']]],
    ]);

    $seen = null;
    $this->fake->on('publish', function ($step, $request) use (&$seen) {
        $seen = $request;

        return null;
    });

    app(SchedulePost::class)->handle($this->user, $post, now()->addHour()->toIso8601String());
    $this->makeDue($post);
    $this->tick();

    expect($seen->text)->toBe('Only for X')
        ->and($seen->idempotencyKey)->toBe($this->target($post)->id)
        ->and($seen->options)->toBe(['reply_settings' => 'following']);
});

/*
| Claim and lease
*/
it('never claims a target twice', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel, $this->fakeChannel($this->team)]);
    $this->makeDue($post);

    $first = app(ClaimDueTargets::class)->handle();
    $second = app(ClaimDueTargets::class)->handle();

    expect($first)->toHaveCount(2)
        ->and($second)->toBe([])
        ->and(array_unique(array_column($first, 'lease_token')))->toHaveCount(2);
});

it('respects the claim limit and takes the oldest first', function () {
    $old = $this->scheduled($this->user, $this->team, [$this->channel]);
    $new = $this->scheduled($this->user, $this->team, [$this->channel]);
    PostTarget::query()->where('post_id', $old->id)->update(['due_at' => now()->subHour()]);
    PostTarget::query()->where('post_id', $new->id)->update(['due_at' => now()->subMinute()]);

    $claimed = app(ClaimDueTargets::class)->handle(limit: 1);

    expect($claimed)->toHaveCount(1)->and($claimed[0]['id'])->toBe($this->target($old)->id);
});

it('ignores a job whose lease token is not the current one', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    [$claim] = app(ClaimDueTargets::class)->handle();

    app(PublishTarget::class)->handle($claim['id'], '00000000-0000-0000-0000-000000000000');

    expect($this->fake->calls)->toBe([])->and($this->target($post)->status)->toBe(PostTargetStatus::Queued);
});

it('claims a queued target again when its job was lost, and the old job then does nothing', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    [$lost] = app(ClaimDueTargets::class)->handle();

    // The lease is still running: nobody else may take it.
    expect(app(ClaimDueTargets::class)->handle())->toBe([]);

    $this->travel(3)->minutes();

    [$again] = app(ClaimDueTargets::class)->handle();

    expect($again['id'])->toBe($lost['id'])->and($again['lease_token'])->not->toBe($lost['lease_token']);

    app(PublishTarget::class)->handle($lost['id'], $lost['lease_token']);
    expect($this->fake->calls)->toBe([]);

    app(PublishTarget::class)->handle($again['id'], $again['lease_token']);
    expect($this->fake->calls)->toBe(['publish'])->and($this->target($post)->status)->toBe(PostTargetStatus::Published);
});

/*
| Checkpoints: a crash must never post twice
*/
it('resumes after a crash without posting twice: reconcile finds the post', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    $target = $this->target($post);

    // The platform accepts the post, then the worker dies before anything is
    // written down: the same as its lease being taken over mid-step.
    $this->fake->on('publish', function ($step, $request, $ctx, $done) use ($target) {
        DB::table('post_targets')->where('id', $target->id)->update(['lease_expires_at' => now()->subMinute()]);
        [$taken] = app(ClaimDueTargets::class)->handle();
        test()->takenOver = $taken;

        return test()->fake->succeed($step, $request, $done);
    });

    [$claim] = app(ClaimDueTargets::class)->handle();
    app(PublishTarget::class)->handle($claim['id'], $claim['lease_token']);

    $step = PublishStep::query()->where('post_target_id', $target->id)->sole();

    // The dead worker wrote nothing: the step is still "started", the target not published.
    expect($step->status)->toBe(PublishStep::STARTED)
        ->and($step->repeatable)->toBeFalse()
        ->and($this->target($post)->status)->toBe(PostTargetStatus::Queued)
        ->and($this->fake->count('publish'))->toBe(1);

    $this->fake->reconcileUsing = fn ($step, $request, $done) => $this->fake->succeed($step, $request, $done);

    app(PublishTarget::class)->handle($this->takenOver['id'], $this->takenOver['lease_token']);

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($post)->external_id)->toBe("ext-{$target->id}-0")
        // Asked the platform instead of posting again.
        ->and($this->fake->reconciled)->toBe(['publish'])
        ->and($this->fake->count('publish'))->toBe(1)
        ->and(PublishAttempt::query()->where('post_target_id', $target->id)->pluck('outcome', 'trigger')->all())
        ->toBe(['schedule' => 'lost_lease', 'recovery' => 'published']);
});

it('runs a step again after a crash only when the platform is sure it did not happen', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    // No answer from the platform: the outcome of a non-repeatable step is unknown.
    $this->fake->on('publish', new TransientError('X did not answer. Try again in a moment.'));
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Retrying)
        ->and(PublishStep::query()->where('post_target_id', $target->id)->value('status'))->toBe(PublishStep::STARTED);

    $this->fake->reconcileUsing = fn () => StepResult::absent();
    $this->travel(2)->minutes();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->fake->reconciled)->toBe(['publish'])
        ->and($this->fake->count('publish'))->toBe(2);
});

it('fails instead of risking a second post when nobody can tell what happened', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->on('publish', new TransientError('X did not answer. Try again in a moment.'));
    $this->tick();
    $this->travel(2)->minutes();
    $this->tick();   // reconcile() answers null: cannot tell

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Failed)
        ->and($target->error_class)->toBe(PublishErrorClass::Retry)
        ->and($target->error_code)->toBe('unknown_platform_error')
        ->and($target->error_message)->toBe("We're not sure this post went out. Check Ada on X before retrying.")
        ->and($this->fake->count('publish'))->toBe(1);

    // No automatic retry.
    $this->travel(1)->days();
    expect($this->tick())->toBe(0);

    // Retry by a person runs the step again: they checked.
    app(RetryTarget::class)->handle($this->user, $post, $target);

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)->and($this->fake->count('publish'))->toBe(2);
});

it('reuses the results of finished steps and never repeats them', function () {
    $file = $this->media->add($this->team);
    $post = $this->scheduled($this->user, $this->team, [$this->channel], extra: ['media' => [['media_id' => $file, 'alt_text' => 'A cat']]]);
    $this->makeDue($post);

    $this->fake->on('publish', new TransientError('X is having problems (HTTP 503).', 503));
    $this->tick();

    $this->fake->reconcileUsing = fn () => StepResult::absent();
    $this->travel(2)->minutes();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        // The upload ran once; only the publish step was run again.
        ->and($this->fake->calls)->toBe(['media:0:upload', 'publish', 'publish']);
});

it('waits for the platform to process media without holding a worker', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->on('publish', StepResult::wait(30), StepResult::wait(30));
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Processing)
        ->and($target->lease_token)->toBeNull()
        ->and($target->processing_since)->not->toBeNull()
        ->and((int) round(now()->diffInSeconds($target->due_at)))->toBe(30)
        ->and($post->fresh()->status)->toBe(PostStatus::Publishing)
        ->and(PublishStep::query()->where('post_target_id', $target->id)->value('status'))->toBe(PublishStep::WAITING);

    // Not yet.
    expect($this->tick())->toBe(0);

    $this->travel(31)->seconds();
    $this->tick();
    expect($this->target($post)->status)->toBe(PostTargetStatus::Processing);

    $this->travel(31)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        // A waiting step is simply run again: it never needs reconciling.
        ->and($this->fake->reconciled)->toBe([])
        ->and(PublishAttempt::query()->where('post_target_id', $target->id)->pluck('outcome')->all())->toBe(['waiting', 'waiting', 'published']);
});

it('puts every publish job on its platform queue, unless that is switched off', function () {
    expect(PublishingPolicy::queueFor('threads'))->toBe('publish-threads')
        ->and(PublishingPolicy::queueFor(null))->toBe(PublishingPolicy::queue());

    config(['publishing.queue_per_platform' => false]);
    expect(PublishingPolicy::queueFor('threads'))->toBe(PublishingPolicy::queue());
});

it('tells the worker every queue to listen on, publishing first', function () {
    $queues = explode(',', trim(Artisan::call('publishing:queues') === 0 ? Artisan::output() : ''));

    expect($queues)->toContain('publish-facebook', 'publish-threads', 'media', 'default')
        ->and(array_search('publish-facebook', $queues, true))->toBeLessThan(array_search('default', $queues, true))
        ->and($queues)->toBe(array_values(array_unique($queues)));
});

it('comes back on the second the platform asked for, not at the next minute', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    Queue::fake([DispatchChannelTargetsJob::class]);
    $this->fake->on('publish', StepResult::wait(5));
    $this->tick();

    Queue::assertPushed(DispatchChannelTargetsJob::class, fn (DispatchChannelTargetsJob $job) => $job->channelId === $this->channel->id
        && (int) round(now()->diffInSeconds($job->delay)) === 5);
});

it('gives up when the platform processes media for too long', function () {
    config(['publishing.max_processing_wait' => 120, 'publishing.processing_wait' => []]);

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->on('publish', StepResult::wait(100), StepResult::wait(100), StepResult::wait(100));

    $this->tick();
    $this->travel(101)->seconds();
    $this->tick();
    $this->travel(101)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Failed)
        ->and($this->target($post)->error_code)->toBe('media_processing_timeout');
});

/*
| Error kinds
*/
it('retries a temporary failure with backoff and gives up after five attempts', function () {
    Event::fake([PostTargetFailed::class, PostFailed::class]);

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->reconcileUsing = fn () => StepResult::absent();
    $this->fake->on('publish', ...array_fill(0, 5, new TransientError('X is having problems (HTTP 502).', 502)));

    $waits = [];

    foreach ([60, 300, 900, 3600] as $attempt => $expected) {
        $this->tick();
        $target = $this->target($post);

        expect($target->status)->toBe(PostTargetStatus::Retrying)
            ->and($target->attempts)->toBe($attempt + 1)
            ->and($target->error_class)->toBe(PublishErrorClass::Retry)
            ->and($target->error_code)->toBe('platform_unavailable')
            ->and($post->fresh()->status)->toBe(PostStatus::Publishing);

        $waits[] = (int) round(now()->diffInSeconds($target->due_at));

        // Not before its time.
        expect($this->tick())->toBe(0);

        $this->travel($expected + 1)->seconds();
    }

    expect($waits)->toBe([60, 300, 900, 3600]);

    $this->tick();
    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Failed)
        ->and($target->attempts)->toBe(5)
        ->and($target->error_class)->toBe(PublishErrorClass::Retry)
        ->and($target->error_message)->toBe("We tried 5 times and X still didn't accept it.")
        ->and($post->fresh()->status)->toBe(PostStatus::Failed)
        ->and($this->fake->count('publish'))->toBe(5);

    Event::assertDispatched(PostTargetFailed::class, 1);
    Event::assertDispatched(PostFailed::class, 1);

    expect(auditEntry('post.failed')->subject_id)->toBe($post->id)
        ->and(PublishAttempt::query()->where('post_target_id', $target->id)->pluck('outcome')->all())->toBe(['retry', 'retry', 'retry', 'retry', 'failed']);
});

it('adds jitter to the backoff', function () {
    config(['publishing.jitter' => 0.1]);

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    $this->fake->on('publish', new TransientError('X is having problems (HTTP 502).', 502));
    $this->tick();

    expect(now()->diffInSeconds($this->target($post)->due_at))->toBeGreaterThanOrEqual(53)->toBeLessThanOrEqual(67);
});

it('waits what the platform asks on a rate limit without using the attempt budget', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->on('publish', new RateLimited('X is limiting requests. Try again later.', 120));
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Retrying)
        ->and($target->attempts)->toBe(0)
        ->and($target->error_code)->toBe('platform_rate_limited')
        ->and((int) round(now()->diffInSeconds($target->due_at)))->toBe(120)
        ->and((int) round(now()->diffInSeconds($this->channel->fresh()->rate_limited_until)))->toBe(120)
        // A 429 is an answer: the step did not happen, nothing to reconcile.
        ->and(PublishStep::query()->where('post_target_id', $target->id)->value('status'))->toBe(PublishStep::FAILED);

    $this->travel(121)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)->and($this->fake->reconciled)->toBe([]);
});

it('holds other posts for a channel that is rate limited', function () {
    $this->channel->forceFill(['rate_limited_until' => now()->addMinutes(10)])->save();

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Scheduled)
        ->and($target->hold_reason)->toBe(HoldReason::RateLimited)
        ->and((int) round(now()->diffInMinutes($target->due_at)))->toBe(10)
        ->and($this->fake->calls)->toBe([]);

    $this->travel(11)->minutes();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published);
});

it('gives up on a rate limit that lasts longer than a day', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->on('publish', new RateLimited('Slow down.', 80000), new RateLimited('Slow down.', 80000));
    $this->tick();
    $this->travel(80001)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Failed)
        ->and($this->target($post)->error_code)->toBe('platform_rate_limited');
});

it('fails at once with the reason in plain words when the platform rejects the content', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->on('publish', new PermanentError('X refused the request (HTTP 403): duplicate content.', 'duplicate_content', 403));
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Failed)
        ->and($target->attempts)->toBe(0)
        ->and($target->error_class)->toBe(PublishErrorClass::UserError)
        ->and($target->error_code)->toBe('duplicate_content')
        ->and($target->error_message)->toBe('X refused the request (HTTP 403): duplicate content.')
        ->and($target->error_detail['http_status'])->toBe(403)
        ->and($post->fresh()->status)->toBe(PostStatus::Failed);

    $this->travel(2)->days();
    expect($this->tick())->toBe(0)->and($this->fake->count('publish'))->toBe(1);
});

it('refreshes a refused token once and carries on', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->on('publish', new AuthExpired('X no longer accepts this connection.', 'token_revoked', 401));
    $this->fake->refreshTo = new TokenSet(accessToken: 'x-access-new', refreshToken: 'x-refresh-new', expiresAt: CarbonImmutable::now()->addHours(2), refreshable: true);

    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->fake->refreshes)->toBe(1)
        ->and($this->fake->count('publish'))->toBe(2)
        ->and($this->channel->fresh()->status)->toBe(ChannelStatus::Active)
        ->and($this->channel->fresh()->credential->access_token)->toBe('x-access-new');
});

it('holds the target and asks for a reconnect when the token cannot be refreshed', function () {
    Event::fake([PostTargetHeld::class, PostTargetFailed::class]);

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->on('publish', new AuthExpired('X no longer accepts this connection. Reconnect the channel.', 'token_revoked', 401));
    $this->fake->refreshError = new AuthExpired('The refresh token was revoked.', 'token_revoked', 400);

    $this->tick();

    $target = $this->target($post);

    expect($this->channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        // Held, not failed (owner decision 6).
        ->and($target->status)->toBe(PostTargetStatus::Scheduled)
        ->and($target->hold_reason)->toBe(HoldReason::ChannelReconnectRequired)
        ->and($target->due_at)->toBeNull()
        ->and($target->error_class)->toBe(PublishErrorClass::ReconnectRequired)
        ->and($target->error_message)->toBe('Ada on X needs to be reconnected before we can post to it.')
        ->and($post->fresh()->status)->toBe(PostStatus::Scheduled)
        ->and(PublishAttempt::query()->where('post_target_id', $target->id)->value('outcome'))->toBe('held');

    Event::assertDispatched(PostTargetHeld::class);
    Event::assertNotDispatched(PostTargetFailed::class);

    // It waits: no tick picks it up.
    $this->travel(3)->days();
    expect($this->tick())->toBe(0);
});

it('holds the target without touching the channel when our own app is refused', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->on('publish', new AppCredentialsError('The X developer app was refused.', 401));
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Scheduled)
        ->and($target->hold_reason)->toBe(HoldReason::AppCredentials)
        ->and((int) round(now()->diffInSeconds($target->due_at)))->toBe(900)
        ->and($this->channel->fresh()->status)->toBe(ChannelStatus::Active);

    // Looked at again later, and then it goes out.
    $this->travel(901)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)->and($this->target($post)->hold_reason)->toBeNull();
});

it('tries an error of our own twice, then fails', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->reconcileUsing = fn () => StepResult::absent();
    $this->fake->on('publish', new RuntimeException('bug'), new RuntimeException('bug'));

    $this->tick();
    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying)->and($this->target($post)->error_code)->toBe('internal_error');

    $this->travel(61)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Failed)
        ->and($this->target($post)->error_class)->toBe(PublishErrorClass::Retry)
        ->and($this->target($post)->error_message)->not->toContain('bug');
});

/*
| Several channels
*/
it('marks a post partly failed when one channel fails for good', function () {
    Event::fake([PostPartiallyPublished::class]);

    $other = $this->fakeChannel($this->team, ['name' => 'Second']);
    $post = $this->scheduled($this->user, $this->team, [$this->channel, $other]);
    $this->makeDue($post);

    $this->fake->on('publish', StepResult::published('ok-1', 'https://fake.example/ok-1'), new PermanentError('X refused the request.'));
    $this->tick();

    $statuses = PostTarget::query()->where('post_id', $post->id)->pluck('status')->map->value->sort()->values()->all();

    expect($statuses)->toBe(['failed', 'published'])
        ->and($post->fresh()->status)->toBe(PostStatus::Partial)
        ->and(auditEntry('post.partially_published'))->not->toBeNull();

    Event::assertDispatched(PostPartiallyPublished::class, 1);
});

it('does not publish a post that was deleted after it was claimed', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    [$claim] = app(ClaimDueTargets::class)->handle();
    DB::table('posts')->where('id', $post->id)->update(['deleted_at' => now()]);

    app(PublishTarget::class)->handle($claim['id'], $claim['lease_token']);

    expect($this->fake->calls)->toBe([])->and($this->target($post)->status)->toBe(PostTargetStatus::Draft);
});
