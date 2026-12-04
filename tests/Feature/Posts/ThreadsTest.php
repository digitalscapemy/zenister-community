<?php

use App\Actions\Posts\RetryTarget;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\StepResult;
use App\Enums\PostTargetStatus;
use App\Models\PublishStep;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team);
    config(['publishing.jitter' => 0]);

    $this->thread = fn () => $this->scheduled($this->user, $this->team, [$this->channel], text: 'One', extra: [
        'chain' => [['text' => 'Two'], ['text' => 'Three'], ['text' => 'Four']],
    ]);
});

it('publishes the parts of a thread in order, each replying to the one before', function () {
    $post = ($this->thread)();
    $this->makeDue($post);

    $seen = [];
    $record = function ($step, $request, $ctx, $done) use (&$seen) {
        $result = $this->fake->succeed($step, $request, $done);
        $seen[$step->key] = $result->data;

        return $result;
    };
    $this->fake->on('publish', $record)->on('thread:1', $record)->on('thread:2', $record)->on('thread:3', $record);

    $this->tick();

    $target = $this->target($post);

    expect($this->fake->calls)->toBe(['publish', 'thread:1', 'thread:2', 'thread:3'])
        ->and($seen['publish']['reply_to'])->toBeNull()
        ->and($seen['thread:1']['reply_to'])->toBe("ext-{$target->id}-0")
        ->and($seen['thread:2']['reply_to'])->toBe("ext-{$target->id}-1")
        ->and($seen['thread:3']['reply_to'])->toBe("ext-{$target->id}-2")
        ->and($target->status)->toBe(PostTargetStatus::Published)
        // The target is the first post of the thread.
        ->and($target->external_id)->toBe("ext-{$target->id}-0")
        ->and(PublishStep::query()->where('post_target_id', $target->id)->orderBy('seq')->pluck('status', 'step_key')->all())
        ->toBe(['publish' => 'succeeded', 'thread:1' => 'succeeded', 'thread:2' => 'succeeded', 'thread:3' => 'succeeded']);
});

it('hands every part of the thread to the connector', function () {
    $file = $this->media->add($this->team);
    $post = $this->scheduled($this->user, $this->team, [$this->channel], text: 'One', extra: [
        'chain' => [['text' => 'Two', 'media' => [['media_id' => $file, 'alt_text' => 'Second picture']]], ['text' => 'Three']],
    ]);
    $this->makeDue($post);

    $request = null;
    $this->fake->on('publish', function ($step, $r) use (&$request) {
        $request = $r;

        return null;
    });
    $this->tick();

    expect($request->text)->toBe('One')
        ->and($request->options['chain'])->toHaveCount(2)
        ->and($request->options['chain'][0]['text'])->toBe('Two')
        ->and($request->options['chain'][0]['media'][0]->id)->toBe($file)
        ->and($request->options['chain'][0]['media'][0]->altText)->toBe('Second picture')
        ->and($request->options['chain'][1])->toBe(['text' => 'Three', 'media' => []]);
});

it('resumes a thread in the middle after a temporary failure, without repeating a part', function () {
    $post = ($this->thread)();
    $this->makeDue($post);

    // Part three gets an error answer (the platform said no): it did not happen.
    $this->fake->on('thread:2', new RateLimited('Slow down.', 60));
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Retrying)
        ->and($this->fake->calls)->toBe(['publish', 'thread:1', 'thread:2']);

    $this->travel(61)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        // One and Two went out once; the engine carried on from Three.
        ->and($this->fake->calls)->toBe(['publish', 'thread:1', 'thread:2', 'thread:2', 'thread:3'])
        ->and($this->fake->reconciled)->toBe([]);
});

it('asks the platform before repeating a thread part whose outcome is unknown', function () {
    $post = ($this->thread)();
    $this->makeDue($post);

    $this->fake->on('thread:2', new TransientError('X did not answer.'));
    $this->tick();

    // It did happen: the platform finds part three.
    $this->fake->reconcileUsing = fn ($step, $request, $done) => $this->fake->succeed($step, $request, $done);

    $this->travel(61)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->fake->reconciled)->toBe(['thread:2'])
        ->and($this->fake->count('thread:2'))->toBe(1)
        ->and($this->fake->calls)->toBe(['publish', 'thread:1', 'thread:2', 'thread:3']);
});

it('continues a failed thread where it stopped when someone presses Retry', function () {
    $post = ($this->thread)();
    $this->makeDue($post);

    $this->fake->on('thread:1', new PermanentError('X refused the request: part two is not allowed.'));
    $this->tick();

    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Failed)->and($this->fake->calls)->toBe(['publish', 'thread:1']);

    app(RetryTarget::class)->handle($this->user, $post, $target);

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        // The first post is not published a second time.
        ->and($this->fake->count('publish'))->toBe(1)
        ->and($this->fake->calls)->toBe(['publish', 'thread:1', 'thread:1', 'thread:2', 'thread:3']);
});

it('waits in the middle of a thread and picks up at the same part', function () {
    $post = ($this->thread)();
    $this->makeDue($post);

    $this->fake->on('thread:1', StepResult::wait(20));
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Processing);

    $this->travel(21)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->fake->calls)->toBe(['publish', 'thread:1', 'thread:1', 'thread:2', 'thread:3']);
});
