<?php

use App\Actions\Series\MaterialiseSeries;
use App\Actions\Series\StartSeries;
use App\Actions\Series\StopSeries;
use App\Actions\Series\UpdateSeries;
use App\Enums\PostStatus;
use App\Exceptions\Posts\NoQueueSlots;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\PostTarget;
use App\Models\QueueSlot;
use App\Posts\SlotAllocator;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

beforeEach(function () {
    // Wednesday 18 November 2026, 02:00 UTC = 10:00 in Kuala Lumpur.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->workspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->planFor($this->team, ['posts.monthly' => 100, 'connectors.allowed' => '*', 'channels.max' => 10]);

    $this->channel = $this->fakeChannel($this->team, ['name' => 'Channel A']);

    // Slots of a channel: [weekday => [times]], in the workspace's timezone.
    $this->slots = function (Channel $channel, array $week): void {
        foreach ($week as $weekday => $times) {
            foreach ($times as $time) {
                QueueSlot::query()->create(['team_id' => $channel->team_id, 'channel_id' => $channel->id, 'weekday' => $weekday, 'local_time' => $time]);
            }
        }
    };

    // When the occurrences of a series go out, in the workspace's timezone, oldest first.
    $this->times = fn (PostSeries $series): array => Post::query()->where('series_id', $series->id)->orderBy('scheduled_at')->get()
        ->map(fn (Post $post) => $post->scheduled_at?->setTimezone('Asia/Kuala_Lumpur')->format('m-d H:i'))
        ->all();

    $this->start = fn (array $repeat, string $day = '2026-11-18', string $text = 'Tip of the day') => app(StartSeries::class)->handle(
        $this->user,
        $this->draft($this->user, $this->team, [$this->channel], $text),
        "{$day}T00:00",
        null,
        $repeat,
        queue: true,
    );
});

it('gives every occurrence the next free queue slot on or after its day', function () {
    // One slot a day at 08:00 (already gone today) and 20:00.
    ($this->slots)($this->channel, array_fill_keys(range(1, 7), ['08:00', '20:00']));

    $series = ($this->start)(['frequency' => 'daily', 'ends' => ['type' => 'after_count', 'count' => 4]]);

    expect($series->uses_queue)->toBeTrue()
        ->and($series->local_time)->toBe('00:00')
        ->and($series->starts_on->toDateString())->toBe('2026-11-18')
        ->and($series->occurrences_created)->toBe(4)
        // Today 08:00 has passed, so the first one takes today 20:00; the others the first slot of their day.
        ->and(($this->times)($series))->toBe(['11-18 20:00', '11-19 08:00', '11-20 08:00', '11-21 08:00']);

    $posts = Post::query()->where('series_id', $series->id)->with('targets')->get();

    foreach ($posts as $post) {
        expect($post->status)->toBe(PostStatus::Scheduled)
            ->and($post->schedule_mode)->toBe('queue')
            ->and($post->series_detached)->toBeFalse()
            ->and($post->targets[0]->slot_at?->equalTo($post->scheduled_at))->toBeTrue()
            // The occurrence is its day; the slot is when it goes out.
            ->and($post->occurrence_at->setTimezone('Asia/Kuala_Lumpur')->format('H:i'))->toBe('00:00');
    }
});

it('moves on to a later day when the slots of its day are taken, and never shares a slot', function () {
    // Mondays and Thursdays only, one slot each.
    ($this->slots)($this->channel, [1 => ['09:00'], 4 => ['09:00']]);

    // Someone already queued a post by hand: it sits in Thursday 19 November.
    $byHand = $this->draft($this->user, $this->team, [$this->channel], 'By hand');
    $this->actingAs($this->user)->postJson("/app/posts/{$byHand->id}/queue")->assertOk();

    $series = ($this->start)(['frequency' => 'weekly', 'weekdays' => [3], 'ends' => ['type' => 'after_count', 'count' => 3]]);

    // Wednesdays 18 and 25 November and 2 December: each takes the next slot that is free.
    expect(($this->times)($series))->toBe(['11-23 09:00', '11-26 09:00', '12-03 09:00'])
        ->and(PostTarget::query()->whereNotNull('slot_at')->pluck('slot_at')->map->getTimestamp()->unique()->count())->toBe(4);
});

it('tops a queue series up as time passes without writing a day twice', function () {
    ($this->slots)($this->channel, array_fill_keys(range(1, 7), ['12:00']));

    $series = ($this->start)(['frequency' => 'daily']);

    expect(Post::query()->where('series_id', $series->id)->count())->toBe(MaterialiseSeries::MAX_PENDING + 1);

    $this->travel(3)->days();

    app(MaterialiseSeries::class)->all();
    app(MaterialiseSeries::class)->all();

    $times = ($this->times)($series->fresh());

    expect($times)->toHaveCount(14)
        ->and(array_unique($times))->toHaveCount(14)
        ->and($times[0])->toBe('11-18 12:00')
        ->and($times[13])->toBe('12-01 12:00');
});

it('keeps an occurrence as a draft when its channel has no free slot', function () {
    ($this->slots)($this->channel, [3 => ['20:00']]);

    $other = $this->fakeChannel($this->team, ['name' => 'Channel B']);

    // The first post cannot be queued at all: the series is not started.
    $post = $this->draft($this->user, $this->team, [$other], 'No slots here');

    expect(fn () => app(StartSeries::class)->handle($this->user, $post, '2026-11-18T00:00', null, ['frequency' => 'daily'], queue: true))
        ->toThrow(NoQueueSlots::class);

    expect(PostSeries::query()->count())->toBe(0)
        ->and($post->fresh()->series_id)->toBeNull();

    // A series whose slots are removed later keeps writing, as drafts.
    $series = ($this->start)(['frequency' => 'weekly', 'weekdays' => [3], 'ends' => ['type' => 'after_count', 'count' => 2]]);
    QueueSlot::query()->where('channel_id', $this->channel->id)->delete();

    app(UpdateSeries::class)->handle($this->user, $series, ['ends' => ['type' => 'after_count', 'count' => 3]]);

    $written = Post::query()->where('series_id', $series->id)->orderBy('occurrence_at')->get();

    // Today's occurrence is written again too: its day is not over.
    expect($written->map(fn (Post $post) => $post->status)->all())->toBe([PostStatus::Draft, PostStatus::Draft, PostStatus::Draft])
        ->and($written->map(fn (Post $post) => $post->occurrence_at->setTimezone('Asia/Kuala_Lumpur')->format('m-d'))->all())->toBe(['11-18', '11-25', '12-02']);
});

it('refuses a queue series that starts on a day that has passed', function () {
    ($this->slots)($this->channel, array_fill_keys(range(1, 7), ['20:00']));

    expect(fn () => ($this->start)(['frequency' => 'daily'], '2026-11-17'))->toThrow(ValidationException::class);
});

it('switches a series between a fixed time and queue slots', function () {
    ($this->slots)($this->channel, array_fill_keys(range(1, 7), ['20:00']));

    $series = app(StartSeries::class)->handle(
        $this->user,
        $this->draft($this->user, $this->team, [$this->channel]),
        '2026-11-19T09:00',
        null,
        ['frequency' => 'daily', 'ends' => ['type' => 'after_count', 'count' => 3]],
    );

    expect(($this->times)($series))->toBe(['11-19 09:00', '11-20 09:00', '11-21 09:00']);

    $series = app(UpdateSeries::class)->handle($this->user, $series, ['uses_queue' => true]);

    expect($series->uses_queue)->toBeTrue()
        ->and(($this->times)($series))->toBe(['11-19 20:00', '11-20 20:00', '11-21 20:00']);

    // Back to a time of its own needs that time.
    expect(fn () => app(UpdateSeries::class)->handle($this->user, $series, ['uses_queue' => false]))->toThrow(ValidationException::class);

    $series = app(UpdateSeries::class)->handle($this->user, $series, ['uses_queue' => false, 'time' => '07:30']);

    expect($series->uses_queue)->toBeFalse()
        ->and($series->local_time)->toBe('07:30')
        ->and(($this->times)($series))->toBe(['11-19 07:30', '11-20 07:30', '11-21 07:30'])
        ->and(PostTarget::query()->whereNotNull('slot_at')->count())->toBe(0);
});

it('stops a queue series, the occurrence waiting in a slot today included', function () {
    ($this->slots)($this->channel, array_fill_keys(range(1, 7), ['20:00']));

    $series = ($this->start)(['frequency' => 'daily', 'ends' => ['type' => 'after_count', 'count' => 3]]);

    expect(Post::query()->where('series_id', $series->id)->count())->toBe(3);

    app(StopSeries::class)->handle($this->user, $series);

    expect(Post::query()->where('series_id', $series->id)->count())->toBe(0)
        ->and($series->fresh()->status)->toBe(PostSeries::ENDED);
});

it('starts and changes a queue series over JSON, and says so in its summary', function () {
    ($this->slots)($this->channel, array_fill_keys(range(1, 7), ['20:00']));

    $this->actingAs($this->user);
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $this->postJson("/app/posts/{$post->id}/repeat", [
        'at' => '2026-11-18T00:00',
        'queue' => true,
        'repeat' => ['frequency' => 'weekly', 'interval' => 2, 'weekdays' => [3, 5]],
    ])
        ->assertCreated()
        ->assertJsonPath('series.uses_queue', true)
        ->assertJsonPath('series.summary', 'Every 2 weeks on Wed, Fri, next free slot')
        ->assertJsonPath('series.interval', 2)
        ->assertJsonPath('post.series.uses_queue', true)
        ->assertJsonPath('post.schedule.mode', 'queue');

    $series = PostSeries::query()->sole();

    // Every second week: 18 and 20 November, then 2 and 4 December.
    expect(array_slice(($this->times)($series), 0, 4))->toBe(['11-18 20:00', '11-20 20:00', '12-02 20:00', '12-04 20:00']);

    $this->patchJson("/app/series/{$series->id}", ['status' => 'paused'])
        ->assertOk()
        ->assertJsonPath('series.status', 'paused');

    $this->patchJson("/app/series/{$series->id}", [
        'status' => 'active',
        'frequency' => 'daily',
        'interval' => 1,
        'uses_queue' => false,
        'time' => '08:15',
        'ends' => ['type' => 'on_date', 'at' => '2026-11-21'],
    ])
        ->assertOk()
        ->assertJsonPath('series.uses_queue', false)
        ->assertJsonPath('series.summary', 'Daily at 08:15')
        ->assertJsonPath('series.ends.type', 'on_date');
});

it('only moves the earliest slot while asked to', function () {
    ($this->slots)($this->channel, array_fill_keys(range(1, 7), ['20:00']));

    $allocator = app(SlotAllocator::class);
    $post = $this->draft($this->user, $this->team, [$this->channel]);
    $targets = $post->targets()->get();
    $later = CarbonImmutable::parse('2026-11-25 00:00', 'Asia/Kuala_Lumpur');

    $inside = SlotAllocator::startingFrom($later, fn () => $allocator->claim($this->team, $targets));
    $after = $allocator->claim($this->team, $targets);

    expect($inside[$targets[0]->id]->setTimezone('Asia/Kuala_Lumpur')->format('m-d H:i'))->toBe('11-25 20:00')
        ->and($after[$targets[0]->id]->setTimezone('Asia/Kuala_Lumpur')->format('m-d H:i'))->toBe('11-18 20:00');
});
