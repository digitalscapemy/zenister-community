<?php

use App\Enums\PostStatus;
use App\Enums\PostTargetStatus as T;
use App\Exceptions\Posts\InvalidTransition;
use App\Models\PostTarget;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

/*
| Target transitions: the product spec section 7.2 and docs/ARCHITECTURE.md
| section 5.4, plus `publishing -> scheduled` (a target held in the middle
| of a publish, owner decision 6).
*/
dataset('legal target transitions', [
    'draft -> scheduled' => [T::Draft, T::Scheduled],
    'scheduled -> draft' => [T::Scheduled, T::Draft],
    'scheduled -> scheduled (move, hold)' => [T::Scheduled, T::Scheduled],
    'scheduled -> queued' => [T::Scheduled, T::Queued],
    'queued -> publishing' => [T::Queued, T::Publishing],
    'queued -> queued (job lost)' => [T::Queued, T::Queued],
    'queued -> scheduled (held)' => [T::Queued, T::Scheduled],
    'publishing -> processing' => [T::Publishing, T::Processing],
    'publishing -> published' => [T::Publishing, T::Published],
    'publishing -> retrying' => [T::Publishing, T::Retrying],
    'publishing -> failed' => [T::Publishing, T::Failed],
    'publishing -> queued (worker died)' => [T::Publishing, T::Queued],
    'publishing -> scheduled (held)' => [T::Publishing, T::Scheduled],
    'processing -> queued' => [T::Processing, T::Queued],
    'processing -> published' => [T::Processing, T::Published],
    'processing -> retrying' => [T::Processing, T::Retrying],
    'processing -> failed' => [T::Processing, T::Failed],
    'retrying -> queued' => [T::Retrying, T::Queued],
    'retrying -> publishing' => [T::Retrying, T::Publishing],
    'retrying -> failed' => [T::Retrying, T::Failed],
    'failed -> scheduled (retry)' => [T::Failed, T::Scheduled],
    'failed -> draft (fix in composer)' => [T::Failed, T::Draft],
    'published -> removed' => [T::Published, T::Removed],
]);

it('allows the documented target transition', function (T $from, T $to) {
    expect($from->canTransitionTo($to))->toBeTrue();
})->with('legal target transitions');

it('refuses every target transition that is not documented', function () {
    $legal = 0;

    foreach (T::cases() as $from) {
        foreach (T::cases() as $to) {
            $legal += (int) $from->canTransitionTo($to);
        }
    }

    // Exactly the 23 rows of the dataset above, nothing else.
    expect($legal)->toBe(23);
});

it('treats published and removed as the end', function () {
    foreach (T::cases() as $to) {
        expect(T::Removed->canTransitionTo($to))->toBeFalse();

        if ($to !== T::Removed) {
            expect(T::Published->canTransitionTo($to))->toBeFalse();
        }
    }

    expect(T::Draft->canTransitionTo(T::Published))->toBeFalse()
        ->and(T::Draft->canTransitionTo(T::Publishing))->toBeFalse()
        ->and(T::Scheduled->canTransitionTo(T::Published))->toBeFalse()
        ->and(T::Failed->canTransitionTo(T::Published))->toBeFalse()
        ->and(T::Queued->canTransitionTo(T::Failed))->toBeFalse();
});

it('shows queued as scheduled and processing as publishing', function () {
    expect(T::Queued->publicValue())->toBe('scheduled')
        ->and(T::Processing->publicValue())->toBe('publishing')
        ->and(T::Retrying->publicValue())->toBe('retrying')
        ->and(T::Failed->publicValue())->toBe('failed');
});

it('moves a target only along a legal transition', function () {
    [$user, $team] = $this->workspace();
    $this->fakePlatform();

    $post = $this->draft($user, $team, [$this->fakeChannel($team)]);
    $target = $this->target($post);

    expect(fn () => $target->transitionTo(T::Published))->toThrow(InvalidTransition::class);
    expect($target->fresh()->status)->toBe(T::Draft);

    $target->transitionTo(T::Scheduled, ['due_at' => now()]);

    expect(PostTarget::query()->find($target->id)->status)->toBe(T::Scheduled);
});

/*
| Post status: derived from the targets, the product spec section 7.3.
*/
it('derives the post status from its targets', function (array $targets, PostStatus $expected) {
    expect(PostStatus::derive($targets))->toBe($expected);
})->with([
    'no targets' => [[], PostStatus::Draft],
    'all draft' => [[T::Draft, T::Draft], PostStatus::Draft],
    'draft + scheduled' => [[T::Draft, T::Scheduled], PostStatus::Scheduled],
    'queued counts as scheduled' => [[T::Queued], PostStatus::Scheduled],
    'any publishing' => [[T::Scheduled, T::Publishing], PostStatus::Publishing],
    'processing' => [[T::Published, T::Processing], PostStatus::Publishing],
    'retrying' => [[T::Failed, T::Retrying], PostStatus::Publishing],
    'all published' => [[T::Published, T::Published], PostStatus::Published],
    'published + removed' => [[T::Published, T::Removed], PostStatus::Published],
    'published + failed' => [[T::Published, T::Failed], PostStatus::Partial],
    'all failed' => [[T::Failed, T::Failed], PostStatus::Failed],
    'published + one still waiting (held)' => [[T::Published, T::Scheduled], PostStatus::Scheduled],
    'published + a target taken back to draft' => [[T::Published, T::Draft], PostStatus::Published],
]);

it('knows the legal and illegal post transitions', function () {
    $legal = [
        [PostStatus::Draft, PostStatus::Scheduled],
        [PostStatus::Scheduled, PostStatus::Draft],
        [PostStatus::Scheduled, PostStatus::Publishing],
        [PostStatus::Publishing, PostStatus::Published],
        [PostStatus::Publishing, PostStatus::Partial],
        [PostStatus::Publishing, PostStatus::Failed],
        [PostStatus::Publishing, PostStatus::Scheduled],
        [PostStatus::Partial, PostStatus::Publishing],
        [PostStatus::Partial, PostStatus::Scheduled],
        [PostStatus::Failed, PostStatus::Publishing],
        [PostStatus::Failed, PostStatus::Scheduled],
        [PostStatus::Failed, PostStatus::Draft],
    ];

    foreach ($legal as [$from, $to]) {
        expect($from->canTransitionTo($to))->toBeTrue("{$from->value} -> {$to->value}");
    }

    $illegal = [
        [PostStatus::Draft, PostStatus::Publishing],
        [PostStatus::Draft, PostStatus::Published],
        [PostStatus::Draft, PostStatus::Failed],
        [PostStatus::Publishing, PostStatus::Draft],
        [PostStatus::Partial, PostStatus::Draft],
        [PostStatus::Partial, PostStatus::Failed],
    ];

    foreach ($illegal as [$from, $to]) {
        expect($from->canTransitionTo($to))->toBeFalse("{$from->value} -> {$to->value}");
    }

    // Published is final.
    foreach (PostStatus::cases() as $to) {
        expect(PostStatus::Published->canTransitionTo($to))->toBeFalse();
    }
});
