<?php

use App\Actions\Posts\DeletePost;
use App\Actions\Posts\ReschedulePost;
use App\Actions\Posts\RetryTarget;
use App\Actions\Posts\SavePost;
use App\Actions\Posts\SchedulePost;
use App\Actions\Posts\UnschedulePost;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Runtime\StepResult;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Exceptions\PlanLimitReached;
use App\Posts\ScheduleTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

beforeEach(function () {
    // A Wednesday in the middle of a month, 02:00 UTC.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->workspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->planFor($this->team, ['posts.monthly' => 5, 'connectors.allowed' => '*', 'channels.max' => 10]);

    $this->a = $this->fakeChannel($this->team);
    $this->b = $this->fakeChannel($this->team);
    $this->c = $this->fakeChannel($this->team);

    $this->november = CarbonImmutable::parse('2026-11-01');
    $this->december = CarbonImmutable::parse('2026-12-01');
});

/*
| "Posts per month" counts per target channel, per calendar month (owner decision 7)
*/
it('counts one per target channel when a post is scheduled, and nothing for a draft', function () {
    $post = $this->draft($this->user, $this->team, [$this->a, $this->b, $this->c]);

    expect($this->postsUsed($this->team))->toBe(0);

    app(SchedulePost::class)->handle($this->user, $post, '2026-11-20T09:00');

    expect($this->postsUsed($this->team))->toBe(3)
        ->and($this->target($post)->usage_period->toDateString())->toBe('2026-11-01');
});

it('refuses to schedule past the limit and reserves nothing when it does', function () {
    $this->scheduled($this->user, $this->team, [$this->a, $this->b, $this->c], '+1 day');

    $post = $this->draft($this->user, $this->team, [$this->a, $this->b, $this->c]);

    expect(fn () => app(SchedulePost::class)->handle($this->user, $post, '2026-11-21T09:00'))->toThrow(PlanLimitReached::class);

    expect($this->postsUsed($this->team))->toBe(3)
        ->and($post->fresh()->status)->toBe(PostStatus::Draft)
        ->and($post->targets()->pluck('status')->map->value->unique()->all())->toBe(['draft']);

    // Two more still fit.
    $small = $this->draft($this->user, $this->team, [$this->a, $this->b]);
    app(SchedulePost::class)->handle($this->user, $small, '2026-11-21T09:00');

    expect($this->postsUsed($this->team))->toBe(5);
});

it('counts a post against the month it is scheduled in, not the month it was written in', function () {
    $post = $this->draft($this->user, $this->team, [$this->a, $this->b]);

    app(SchedulePost::class)->handle($this->user, $post, '2026-12-03T09:00');

    expect($this->postsUsed($this->team, $this->november))->toBe(0)
        ->and($this->postsUsed($this->team, $this->december))->toBe(2);
});

it('gives the reservation back when a post is moved to draft', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->a, $this->b], '+1 day');

    app(UnschedulePost::class)->handle($this->user, $post);

    expect($this->postsUsed($this->team))->toBe(0)
        ->and($post->fresh()->status)->toBe(PostStatus::Draft)
        ->and($post->fresh()->scheduled_at)->toBeNull()
        ->and($this->target($post)->usage_period)->toBeNull()
        ->and($this->target($post)->due_at)->toBeNull()
        ->and(auditEntry('post.unscheduled')->subject_id)->toBe($post->id);
});

it('gives the reservation back when a scheduled post is deleted or a channel is removed from it', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->a, $this->b, $this->c], '+1 day');

    app(SavePost::class)->handle($this->user, $this->team, ['targets' => [['channel_id' => $this->a->id], ['channel_id' => $this->b->id]]], $post);
    expect($this->postsUsed($this->team))->toBe(2);

    app(DeletePost::class)->handle($this->user, $post->fresh());
    expect($this->postsUsed($this->team))->toBe(0);
});

it('moves the reservation to the new month when a post is rescheduled across a month boundary', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->a, $this->b], '+1 day');

    app(ReschedulePost::class)->handle($this->user, $post, '2026-12-01T00:30');

    expect($this->postsUsed($this->team, $this->november))->toBe(0)
        ->and($this->postsUsed($this->team, $this->december))->toBe(2)
        ->and($this->target($post)->usage_period->toDateString())->toBe('2026-12-01')
        ->and($this->target($post)->scheduled_at->toIso8601String())->toBe('2026-12-01T00:30:00+00:00');

    // Moving within the month changes nothing.
    app(ReschedulePost::class)->handle($this->user, $post->fresh(), '2026-12-15T10:00');
    expect($this->postsUsed($this->team, $this->december))->toBe(2);
});

it('cuts the month in the workspace timezone', function () {
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();

    // 30 Nov 23:30 UTC is already 1 Dec 07:30 in Kuala Lumpur.
    $post = $this->draft($this->user, $this->team->fresh(), [$this->a]);
    app(SchedulePost::class)->handle($this->user, $post, '2026-11-30T23:30:00Z');

    expect($this->postsUsed($this->team, $this->december))->toBe(1)
        ->and($this->postsUsed($this->team, $this->november))->toBe(0);

    // 30 Nov 15:59 UTC is still 30 Nov 23:59 there.
    $other = $this->draft($this->user, $this->team->fresh(), [$this->a]);
    app(SchedulePost::class)->handle($this->user, $other, '2026-11-30T15:59:00Z');

    expect($this->postsUsed($this->team, $this->november))->toBe(1);
});

it('keeps the reservation of a published or failed target, and does not charge a retry again', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->a, $this->b]);
    $this->makeDue($post);

    $this->fake->on('publish', StepResult::published('ok', null), new PermanentError('X refused the request.'));
    $this->tick();

    expect($this->postsUsed($this->team))->toBe(2);

    $failed = $post->targets()->where('status', 'failed')->sole();
    app(RetryTarget::class)->handle($this->user, $post, $failed);

    expect($failed->fresh()->status)->toBe(PostTargetStatus::Published)->and($this->postsUsed($this->team))->toBe(2);
});

/*
| Time: stored in UTC with the timezone it was picked in
*/
it('stores the time in UTC next to the timezone it was picked in', function () {
    Queue::fake();

    $post = $this->draft($this->user, $this->team, [$this->a]);
    $post = app(SchedulePost::class)->handle($this->user, $post, '2026-12-01T09:00', 'Asia/Kuala_Lumpur');

    expect($post->scheduled_at->toIso8601String())->toBe('2026-12-01T01:00:00+00:00')
        ->and($post->timezone)->toBe('Asia/Kuala_Lumpur')
        ->and($post->schedule_mode)->toBe('at')
        ->and($post->status)->toBe(PostStatus::Scheduled)
        ->and($this->target($post)->scheduled_at->toIso8601String())->toBe('2026-12-01T01:00:00+00:00')
        ->and($this->target($post)->due_at->toIso8601String())->toBe('2026-12-01T01:00:00+00:00')
        ->and(auditEntry('post.scheduled')->changes['timezone'])->toBe('Asia/Kuala_Lumpur');
});

it('uses the workspace timezone when none is given', function () {
    $this->team->forceFill(['timezone' => 'Europe/Berlin'])->save();

    $post = $this->draft($this->user, $this->team->fresh(), [$this->a]);
    $post = app(SchedulePost::class)->handle($this->user, $post, '2026-12-01T09:00');

    expect($post->scheduled_at->toIso8601String())->toBe('2026-12-01T08:00:00+00:00')->and($post->timezone)->toBe('Europe/Berlin');
});

it('reads the same wall clock time correctly on both sides of a daylight saving change', function () {
    // New York: clocks go forward on 8 March 2026 and back on 1 November 2026.
    expect(ScheduleTime::resolve('2026-03-07T09:00', 'America/New_York')->toIso8601String())->toBe('2026-03-07T14:00:00+00:00')
        ->and(ScheduleTime::resolve('2026-03-09T09:00', 'America/New_York')->toIso8601String())->toBe('2026-03-09T13:00:00+00:00')
        ->and(ScheduleTime::resolve('2026-10-31T09:00', 'America/New_York')->toIso8601String())->toBe('2026-10-31T13:00:00+00:00')
        ->and(ScheduleTime::resolve('2026-11-02T09:00', 'America/New_York')->toIso8601String())->toBe('2026-11-02T14:00:00+00:00');
});

it('refuses a wall clock time that does not exist when the clocks go forward', function () {
    // 02:30 on 8 March 2026 does not exist in New York.
    expect(fn () => ScheduleTime::resolve('2026-03-08T02:30', 'America/New_York'))->toThrow(ValidationException::class);

    // The same wall clock time exists in a zone without a change that day.
    expect(ScheduleTime::resolve('2026-03-08T02:30', 'Asia/Kuala_Lumpur')->toIso8601String())->toBe('2026-03-07T18:30:00+00:00');
});

it('takes the first of the two times when the clocks go back', function () {
    // 01:30 on 1 November 2026 happens twice in New York: first at UTC-4, then at UTC-5.
    expect(ScheduleTime::resolve('2026-11-01T01:30', 'America/New_York')->toIso8601String())->toBe('2026-11-01T05:30:00+00:00');
});

it('takes a time with an offset as an exact instant, whatever the timezone', function () {
    expect(ScheduleTime::resolve('2026-12-01T09:00:00+08:00', 'America/New_York')->toIso8601String())->toBe('2026-12-01T01:00:00+00:00')
        ->and(ScheduleTime::resolve('2026-12-01T01:00:00Z', 'Asia/Tokyo')->toIso8601String())->toBe('2026-12-01T01:00:00+00:00');
});

it('refuses a time in the past and a time it cannot read', function () {
    $post = $this->draft($this->user, $this->team, [$this->a]);

    expect(fn () => app(SchedulePost::class)->handle($this->user, $post, '2026-11-17T09:00'))->toThrow(ValidationException::class)
        ->and(fn () => app(SchedulePost::class)->handle($this->user, $post, 'next tuesday'))->toThrow(ValidationException::class);

    expect($post->fresh()->status)->toBe(PostStatus::Draft)->and($this->postsUsed($this->team))->toBe(0);
});

it('falls back to UTC for a timezone that is not a real one', function () {
    $this->team->forceFill(['timezone' => 'Mars/Olympus'])->save();

    expect(ScheduleTime::zone($this->team->fresh()))->toBe('UTC')
        ->and(ScheduleTime::zone($this->team->fresh(), 'Asia/Tokyo'))->toBe('Asia/Tokyo');
});

it('keeps a channel with its own time apart from the rest, and moves it by the same distance', function () {
    Queue::fake();

    $post = app(SavePost::class)->handle($this->user, $this->team, [
        'text' => 'Hello',
        'timezone' => 'Asia/Kuala_Lumpur',
        'targets' => [
            ['channel_id' => $this->a->id],
            ['channel_id' => $this->b->id, 'scheduled_at' => '2026-11-22T18:00'],
        ],
    ]);

    $post = app(SchedulePost::class)->handle($this->user, $post, '2026-11-20T09:00', 'Asia/Kuala_Lumpur');

    expect($this->target($post, $this->a)->scheduled_at->toIso8601String())->toBe('2026-11-20T01:00:00+00:00')
        ->and($this->target($post, $this->b)->scheduled_at->toIso8601String())->toBe('2026-11-22T10:00:00+00:00')
        ->and($this->target($post, $this->b)->has_time_override)->toBeTrue()
        // The post's own time is its earliest target.
        ->and($post->scheduled_at->toIso8601String())->toBe('2026-11-20T01:00:00+00:00');

    // One day later for the post: both move one day.
    app(ReschedulePost::class)->handle($this->user, $post, '2026-11-21T09:00', 'Asia/Kuala_Lumpur');

    expect($this->target($post, $this->a)->scheduled_at->toIso8601String())->toBe('2026-11-21T01:00:00+00:00')
        ->and($this->target($post, $this->b)->scheduled_at->toIso8601String())->toBe('2026-11-23T10:00:00+00:00');

    // Only one channel moves.
    app(ReschedulePost::class)->handle($this->user, $post->fresh(), '2026-11-25T12:00:00Z', targetId: $this->target($post, $this->a)->id);

    expect($this->target($post, $this->a)->scheduled_at->toIso8601String())->toBe('2026-11-25T12:00:00+00:00')
        ->and($this->target($post, $this->b)->scheduled_at->toIso8601String())->toBe('2026-11-23T10:00:00+00:00');
});
