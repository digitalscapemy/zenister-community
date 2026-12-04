<?php

use App\Actions\Posts\RetryTarget;
use App\Connectors\Exceptions\RestartPlan;
use App\Connectors\Runtime\StepResult;
use App\Enums\PostTargetStatus;
use App\Enums\PublishErrorClass;
use App\Models\PublishAttempt;
use App\Models\PublishStep;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

/*
| "Restart the plan": a connector found that an upload session an earlier,
| checkpointed step had opened is gone. The engine cuts the checkpoint back
| to that step and runs the plan again from there. A few times at most, and
| never across a step that may have created the public post.
*/

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    config(['publishing.jitter' => 0, 'publishing.max_plan_restarts' => 2, 'publishing.plan_restart_delay' => 5]);

    // Two files: `media:0:upload` plays the step that opens a session, `media:1:upload` the one that uses it.
    $this->withTwoFiles = function () {
        $post = $this->scheduled($this->user, $this->team, [$this->channel], extra: ['media' => [
            ['media_id' => $this->media->add($this->team)],
            ['media_id' => $this->media->add($this->team)],
        ]]);
        $this->makeDue($post);

        return $post;
    };

    $this->sessionLost = fn (string $from = 'media:0:upload') => new RestartPlan($from, 'X closed the upload before it was finished. Nothing was posted. Try again.', 404);
});

it('throws the checkpoint away from the named step and runs the plan again from there', function () {
    $post = ($this->withTwoFiles)();
    $sessions = [];

    $this->fake
        ->on('media:0:upload', StepResult::done(['session' => 'first']), StepResult::done(['session' => 'second']))
        ->on('media:1:upload', ($this->sessionLost)(), function ($step, $request, $ctx, $done) use (&$sessions) {
            $sessions[] = $done->get('media:0:upload')['session'] ?? null;

            return null;
        });

    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Retrying)
        ->and($target->due_at->equalTo(now()->addSeconds(5)))->toBeTrue()
        ->and($target->lease_token)->toBeNull()
        // A restart is not a failed attempt: the retry budget is untouched.
        ->and($target->attempts)->toBe(0)
        ->and($target->error_class)->toBe(PublishErrorClass::Retry)
        ->and($target->error_detail['restarts'])->toBe(1)
        ->and($target->error_detail['restart_from'])->toBe('media:0:upload')
        ->and(PublishStep::query()->where('post_target_id', $target->id)->count())->toBe(0)
        ->and(PublishAttempt::query()->where('post_target_id', $target->id)->sole()->outcome)->toBe(PublishAttempt::RESTARTED);

    // Not before the delay has passed.
    expect($this->tick())->toBe(0);

    $this->travel(6)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->fake->calls)->toBe(['media:0:upload', 'media:1:upload', 'media:0:upload', 'media:1:upload', 'publish'])
        // The second run of the later step saw the NEW session, not the dead one.
        ->and($sessions)->toBe(['second']);
});

it('keeps the steps before the named one', function () {
    $post = ($this->withTwoFiles)();

    // The second file's own step is the one to start over from.
    $this->fake->on('media:1:upload', ($this->sessionLost)('media:1:upload'));

    $this->tick();
    $this->travel(6)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->fake->calls)->toBe(['media:0:upload', 'media:1:upload', 'media:1:upload', 'publish']);
});

it('stops restarting after the allowed number and fails with a clean checkpoint', function () {
    $post = ($this->withTwoFiles)();

    $this->fake->on('media:1:upload', ($this->sessionLost)(), ($this->sessionLost)(), ($this->sessionLost)(), ($this->sessionLost)());

    foreach ([1, 2, 3, 4, 5] as $ignored) {
        $this->tick();
        $this->travel(6)->seconds();
    }

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Failed)
        ->and($target->error_class)->toBe(PublishErrorClass::Retry)
        ->and($target->error_message)->toContain('Nothing was posted')
        // Two restarts, then the third loss ends it: it cannot loop.
        ->and($this->fake->count('media:1:upload'))->toBe(3)
        ->and($this->fake->count('publish'))->toBe(0)
        ->and(PublishAttempt::query()->where('post_target_id', $target->id)->orderBy('attempt_no')->pluck('outcome')->all())
        ->toBe([PublishAttempt::RESTARTED, PublishAttempt::RESTARTED, PublishAttempt::FAILED])
        // The dead session is gone from the checkpoint, so "Retry" starts a new upload.
        ->and(PublishStep::query()->where('post_target_id', $target->id)->count())->toBe(0);

    app(RetryTarget::class)->handle($this->user, $post, $target);
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Retrying)
        // The count starts again after a failure a person retried.
        ->and($this->target($post)->error_detail['restarts'])->toBe(1);

    $this->travel(6)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)->and($this->fake->count('publish'))->toBe(1);
});

it('never throws away a step that created the public post', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel], text: 'One', extra: [
        'chain' => [['text' => 'Two']],
    ]);
    $this->makeDue($post);

    // The first part is live; the second part asks to start over from it.
    $this->fake->on('thread:1', ($this->sessionLost)('publish'));

    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Failed)
        ->and($target->error_class)->toBe(PublishErrorClass::UserError)
        ->and($this->fake->count('publish'))->toBe(1)
        ->and(PublishStep::query()->where('post_target_id', $target->id)->where('step_key', 'publish')->value('status'))->toBe(PublishStep::SUCCEEDED);

    // And it stays that way: nothing claims it again.
    $this->travel(10)->minutes();

    expect($this->tick())->toBe(0)->and($this->fake->count('publish'))->toBe(1);
});

it('treats a restart from a step the plan does not have as an ordinary failure', function () {
    $post = ($this->withTwoFiles)();

    $this->fake->on('media:1:upload', ($this->sessionLost)('no-such-step'));
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Failed)
        ->and($target->error_message)->toContain('Nothing was posted')
        // Nothing was thrown away.
        ->and(PublishStep::query()->where('post_target_id', $target->id)->where('status', PublishStep::SUCCEEDED)->pluck('step_key')->all())->toBe(['media:0:upload']);
});

it('does not restart from a step that comes after the one that failed', function () {
    $post = ($this->withTwoFiles)();

    $this->fake->on('media:0:upload', ($this->sessionLost)('media:1:upload'));
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Failed);
});
