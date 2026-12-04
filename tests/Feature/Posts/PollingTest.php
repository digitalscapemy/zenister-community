<?php

use App\Connectors\Runtime\StepResult;
use App\Enums\PostTargetStatus;
use App\Jobs\DispatchChannelTargetsJob;
use App\Models\PublishAttempt;
use App\Models\PublishStep;
use App\Posts\PublishingPolicy;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

/*
| How the engine looks again at a step that answered "not ready yet".
| phpunit.xml switches this off for the rest of the suite (every wait goes
| back to the queue there); here it is as in production.
*/

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team);

    config([
        'publishing.jitter' => 0,
        'publishing.poll' => ['fast' => 2, 'fast_for' => 20, 'medium' => 5, 'medium_for' => 120, 'inline_max_delay' => 3, 'inline_budget' => 20, 'run_budget' => 40],
    ]);

    Sleep::fake();
    Sleep::syncWithCarbon();

    $this->thread = fn () => $this->scheduled($this->user, $this->team, [$this->channel], text: 'One', extra: [
        'chain' => [['text' => 'Two'], ['text' => 'Three'], ['text' => 'Four']],
    ]);
});

it('looks sooner while a wait is young, never later than the connector asked', function () {
    expect(PublishingPolicy::pollDelay(5, 0))->toBe(2)
        ->and(PublishingPolicy::pollDelay(20, 19))->toBe(2)
        ->and(PublishingPolicy::pollDelay(20, 20))->toBe(5)
        ->and(PublishingPolicy::pollDelay(20, 119))->toBe(5)
        ->and(PublishingPolicy::pollDelay(20, 120))->toBe(20)
        // An upload that yields with wait(1) carries on at once, however long it has run.
        ->and(PublishingPolicy::pollDelay(1, 5000))->toBe(1)
        ->and(PublishingPolicy::pollDelay(0, 0))->toBe(1);

    expect(PublishingPolicy::pollsInline(2, 0))->toBeTrue()
        ->and(PublishingPolicy::pollsInline(2, 18))->toBeTrue()
        ->and(PublishingPolicy::pollsInline(2, 19))->toBeFalse()
        ->and(PublishingPolicy::pollsInline(5, 0))->toBeFalse();
});

it('spends a short wait in the running job and publishes in one go', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->on('publish', StepResult::wait(5), StepResult::wait(5));
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($this->fake->calls)->toBe(['publish', 'publish', 'publish'])
        ->and(PublishAttempt::query()->where('post_target_id', $target->id)->pluck('outcome')->all())->toBe(['published']);

    Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(2)->seconds()]);
});

it('publishes a thread whose every part needs a moment without going back to the queue', function () {
    $post = ($this->thread)();
    $this->makeDue($post);

    foreach (['publish', 'thread:1', 'thread:2', 'thread:3'] as $part) {
        $this->fake->on($part, StepResult::wait(5));
    }

    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->fake->calls)->toBe(['publish', 'publish', 'thread:1', 'thread:1', 'thread:2', 'thread:2', 'thread:3', 'thread:3']);

    Sleep::assertSleptTimes(4);
});

it('goes back to the queue once the job has polled long enough, on the platform queue', function () {
    Queue::fake([DispatchChannelTargetsJob::class]);

    $post = $this->scheduled($this->user, $this->team, [$this->channel]);
    $this->makeDue($post);

    $this->fake->on('publish', ...array_fill(0, 30, StepResult::wait(20)));
    $this->tick();

    $target = $this->target($post);
    $row = PublishStep::query()->where('post_target_id', $target->id)->first();

    // 2 s at a time while the job is younger than 20 s, then parked.
    expect($target->status)->toBe(PostTargetStatus::Processing)
        ->and($target->lease_token)->toBeNull()
        ->and($row->status)->toBe(PublishStep::WAITING)
        ->and($row->result['waiting_since'] ?? null)->not->toBeNull()
        ->and($this->fake->count('publish'))->toBe(11);

    Queue::assertPushedOn("publish-{$this->channel->platform}", DispatchChannelTargetsJob::class);
});

it('keeps the pace of the step that waits, not of the whole post', function () {
    // The post has been processing for ten minutes (a video in an earlier
    // part, say); the part that waits now is still looked at after 2 seconds.
    $post = ($this->thread)();
    $this->makeDue($post);
    $post->targets()->update(['processing_since' => now()->subMinutes(10)]);

    $this->fake->on('thread:3', StepResult::wait(20), StepResult::wait(20));
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published);
    Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(2)->seconds()]);
});

it('carries a long run on in a fresh job instead of running into the timeout', function () {
    Queue::fake([DispatchChannelTargetsJob::class]);

    $post = ($this->thread)();
    $this->makeDue($post);

    $this->fake->on('thread:1', function () {
        $this->travel(45)->seconds();

        return null;
    });

    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Processing)
        ->and($this->fake->calls)->toBe(['publish', 'thread:1'])
        ->and(PublishStep::query()->where('post_target_id', $target->id)->where('status', PublishStep::SUCCEEDED)->count())->toBe(2);

    Queue::assertPushed(DispatchChannelTargetsJob::class, fn (DispatchChannelTargetsJob $job) => (int) round(now()->diffInSeconds($job->delay)) === 1);

    $this->travel(1)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->fake->calls)->toBe(['publish', 'thread:1', 'thread:2', 'thread:3']);
});
