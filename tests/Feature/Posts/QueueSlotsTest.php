<?php

use App\Actions\Channels\SetChannelPaused;
use App\Actions\Channels\UpdateQueueSlots;
use App\Actions\Engine\SettlePost;
use App\Actions\Posts\DeletePost;
use App\Actions\Posts\QueuePost;
use App\Actions\Posts\ReschedulePost;
use App\Actions\Posts\SchedulePost;
use App\Actions\Posts\UnschedulePost;
use App\Enums\HoldReason;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Enums\TeamRole;
use App\Exceptions\PlanLimitReached;
use App\Exceptions\Posts\InvalidPostState;
use App\Exceptions\Posts\NoQueueSlots;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\QueueSlot;
use App\Models\User;
use App\Posts\SlotAllocator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

/**
 * Give a channel its weekly slots: [[weekday, 'HH:MM'], ...].
 *
 * @param  list<array{0: int, 1: string}>  $slots
 */
function slots(Channel $channel, array $slots): void
{
    QueueSlot::query()->where('channel_id', $channel->id)->delete();

    foreach ($slots as [$weekday, $time]) {
        QueueSlot::query()->create(['team_id' => $channel->team_id, 'channel_id' => $channel->id, 'weekday' => $weekday, 'local_time' => $time]);
    }
}

/**
 * @return list<string>
 */
function upcoming(Channel $channel, int $count): array
{
    return array_map(fn (CarbonImmutable $at) => $at->toIso8601ZuluString(), app(SlotAllocator::class)->upcoming($channel->fresh(), $count));
}

/**
 * SchedulePost, but the unique index refuses the first `$refusals` tries:
 * what a request sees when another one takes the slot it picked.
 */
class RacingSchedulePost extends SchedulePost
{
    public static int $refusals = 0;

    public static int $calls = 0;

    public function handle(User $actor, Post $post, ?string $at = null, ?string $timezone = null, ?string $targetId = null, bool $queue = false): Post
    {
        self::$calls++;

        if (self::$refusals-- > 0) {
            throw new UniqueConstraintViolationException('sqlite', 'update "post_targets" set "slot_at" = ?', [], new RuntimeException('UNIQUE constraint failed: post_targets.channel_id, post_targets.slot_at'));
        }

        return parent::handle($actor, $post, $at, $timezone, $targetId, $queue);
    }
}

beforeEach(function () {
    RacingSchedulePost::$refusals = 0;
    RacingSchedulePost::$calls = 0;

    // Wednesday 18 November 2026, 02:00 UTC = 10:00 in Kuala Lumpur.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->workspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->planFor($this->team, ['posts.monthly' => 50, 'connectors.allowed' => '*', 'channels.max' => 10]);

    $this->a = $this->fakeChannel($this->team, ['name' => 'Channel A']);
    $this->b = $this->fakeChannel($this->team, ['name' => 'Channel B']);
});

/*
| Next free slot
*/
it('reads slots in the workspace timezone and walks across days and weeks', function () {
    // Wed 09:00 has passed today (it is 10:00), Wed 20:30 has not.
    slots($this->a, [[3, '09:00'], [3, '20:30'], [5, '12:15']]);

    expect(upcoming($this->a, 4))->toBe([
        '2026-11-18T12:30:00Z', // Wed 20:30 MYT
        '2026-11-20T04:15:00Z', // Fri 12:15 MYT
        '2026-11-25T01:00:00Z', // next Wed 09:00 MYT
        '2026-11-25T12:30:00Z',
    ]);
});

it('follows the workspace timezone when it changes', function () {
    slots($this->a, [[3, '20:30']]);

    $this->team->forceFill(['timezone' => 'America/New_York'])->save();

    // It is Tuesday 21:00 in New York; Wednesday 20:30 there is 01:30 UTC on Thursday.
    expect(upcoming($this->a, 1))->toBe(['2026-11-19T01:30:00Z']);
});

it('keeps the wall clock time across a daylight saving change', function () {
    $this->team->forceFill(['timezone' => 'America/New_York'])->save();
    // Friday 12 March 2027. The clocks go forward on Sunday the 14th at 02:00.
    $this->travelTo(CarbonImmutable::parse('2027-03-12 12:00:00', 'UTC'));

    slots($this->a, [[6, '09:00'], [7, '02:30'], [7, '03:30'], [7, '09:00'], [1, '09:00']]);

    expect(upcoming($this->a, 4))->toBe([
        '2027-03-13T14:00:00Z', // Sat 09:00 EST
        // Sun 02:30 does not exist: it runs right after the gap, on the same instant as the 03:30 slot, once.
        '2027-03-14T07:30:00Z',
        '2027-03-14T13:00:00Z', // Sun 09:00 EDT: still 09:00 on the wall
        '2027-03-15T13:00:00Z',
    ]);
});

it('uses a slot in the repeated hour once when the clocks go back', function () {
    $this->team->forceFill(['timezone' => 'America/New_York'])->save();
    // Saturday 6 November 2027. The clocks go back on Sunday the 7th at 02:00.
    $this->travelTo(CarbonImmutable::parse('2027-11-06 20:00:00', 'UTC'));

    slots($this->a, [[7, '01:30'], [7, '09:00']]);

    expect(upcoming($this->a, 3))->toBe([
        '2027-11-07T05:30:00Z', // the first 01:30 (EDT)
        '2027-11-07T14:00:00Z', // 09:00 EST
        '2027-11-14T06:30:00Z',
    ]);
});

it('has no next slot for a channel without slots', function () {
    expect(upcoming($this->a, 3))->toBe([]);
});

/*
| Add to queue
*/
it('puts each channel of a post into its own next free slot', function () {
    slots($this->a, [[3, '20:30'], [4, '09:00']]);
    slots($this->b, [[5, '12:15']]);

    $post = app(QueuePost::class)->handle($this->user, $this->draft($this->user, $this->team, [$this->a, $this->b]));

    $a = $this->target($post, $this->a);
    $b = $this->target($post, $this->b);

    expect($post->status)->toBe(PostStatus::Scheduled)
        ->and($post->schedule_mode)->toBe('queue')
        ->and($post->scheduled_at->toIso8601ZuluString())->toBe('2026-11-18T12:30:00Z')
        ->and($a->status)->toBe(PostTargetStatus::Scheduled)
        ->and($a->slot_at->toIso8601ZuluString())->toBe('2026-11-18T12:30:00Z')
        ->and($a->scheduled_at->equalTo($a->slot_at))->toBeTrue()
        ->and($a->due_at->equalTo($a->slot_at))->toBeTrue()
        ->and($b->slot_at->toIso8601ZuluString())->toBe('2026-11-20T04:15:00Z')
        ->and($this->postsUsed($this->team))->toBe(2)
        ->and(auditEntry('post.scheduled')->changes['mode'])->toBe('queue');

    // The next post takes the slots after those.
    $second = app(QueuePost::class)->handle($this->user, $this->draft($this->user, $this->team, [$this->a, $this->b]));

    expect($this->target($second, $this->a)->slot_at->toIso8601ZuluString())->toBe('2026-11-19T01:00:00Z')
        ->and($this->target($second, $this->b)->slot_at->toIso8601ZuluString())->toBe('2026-11-27T04:15:00Z');
});

it('refuses to queue for a channel without slots and schedules nothing', function () {
    slots($this->a, [[3, '20:30']]);

    $post = $this->draft($this->user, $this->team, [$this->a, $this->b]);

    try {
        app(QueuePost::class)->handle($this->user, $post);
        $this->fail('Expected NoQueueSlots.');
    } catch (NoQueueSlots $problem) {
        expect($problem->errorCode())->toBe('no_queue_slots')
            ->and($problem->channelIds)->toBe([$this->b->id])
            ->and($problem->getMessage())->toContain('Channel B');
    }

    expect($post->fresh()->status)->toBe(PostStatus::Draft)
        ->and(PostTarget::query()->whereNotNull('slot_at')->count())->toBe(0)
        ->and($this->postsUsed($this->team))->toBe(0);
});

it('counts queued posts against the monthly allowance', function () {
    $this->planFor($this->team, ['posts.monthly' => 1, 'connectors.allowed' => '*', 'channels.max' => 10]);
    slots($this->a, [[3, '20:30'], [4, '09:00']]);

    app(QueuePost::class)->handle($this->user, $this->draft($this->user, $this->team, [$this->a]));

    $second = $this->draft($this->user, $this->team, [$this->a]);

    expect(fn () => app(QueuePost::class)->handle($this->user, $second))->toThrow(PlanLimitReached::class);
    expect($this->target($second)->status)->toBe(PostTargetStatus::Draft)
        ->and(upcoming($this->a, 1))->toBe(['2026-11-19T01:00:00Z']);
});

it('only lets members who may publish add to the queue', function () {
    slots($this->a, [[3, '20:30']]);

    $contributor = $this->member($this->team, TeamRole::Contributor);
    $post = $this->draft($contributor, $this->team, [$this->a]);

    expect(fn () => app(QueuePost::class)->handle($contributor, $post))->toThrow(AuthorizationException::class);
    expect($this->target($post)->slot_at)->toBeNull();
});

/*
| No double booking
*/
it('cannot hold two live posts in one slot of a channel: the unique index refuses it', function () {
    slots($this->a, [[3, '20:30']]);

    $first = app(QueuePost::class)->handle($this->user, $this->draft($this->user, $this->team, [$this->a]));
    $slot = $this->target($first)->slot_at;

    // A second request that read the queue before the first one wrote: it picks the same slot.
    $second = $this->scheduled($this->user, $this->team, [$this->a], '+2 hours');

    expect(fn () => PostTarget::query()->whereKey($this->target($second)->id)->update(['slot_at' => $slot]))
        ->toThrow(UniqueConstraintViolationException::class);

    // The same slot of another channel is another slot.
    $other = $this->scheduled($this->user, $this->team, [$this->b], '+2 hours');
    PostTarget::query()->whereKey($this->target($other)->id)->update(['slot_at' => $slot]);

    // A draft does not hold a slot, so it may carry a stale one.
    $draft = $this->draft($this->user, $this->team, [$this->a]);
    PostTarget::query()->whereKey($this->target($draft)->id)->update(['slot_at' => $slot]);

    expect(PostTarget::query()->where('slot_at', $slot)->count())->toBe(3);
});

it('looks again when the unique index refuses the slot it picked, and gives up after a few tries', function () {
    slots($this->a, [[3, '20:30'], [4, '09:00']]);

    // Another request took the slot between this one reading the queue and writing its target.
    RacingSchedulePost::$refusals = 1;
    $post = (new QueuePost(app(RacingSchedulePost::class)))->handle($this->user, $this->draft($this->user, $this->team, [$this->a]));

    expect(RacingSchedulePost::$calls)->toBe(2)
        ->and($this->target($post)->slot_at->toIso8601ZuluString())->toBe('2026-11-18T12:30:00Z')
        ->and($this->postsUsed($this->team))->toBe(1);

    RacingSchedulePost::$refusals = 99;
    $stuck = $this->draft($this->user, $this->team, [$this->a]);

    expect(fn () => (new QueuePost(app(RacingSchedulePost::class)))->handle($this->user, $stuck))->toThrow(InvalidPostState::class);
    expect($this->target($stuck)->status)->toBe(PostTargetStatus::Draft);
});

/*
| A slot is freed when its post leaves it
*/
it('frees the slot when the post is moved to draft', function () {
    slots($this->a, [[3, '20:30'], [4, '09:00']]);

    $post = app(QueuePost::class)->handle($this->user, $this->draft($this->user, $this->team, [$this->a]));

    app(UnschedulePost::class)->handle($this->user, $post);

    expect(upcoming($this->a, 1))->toBe(['2026-11-18T12:30:00Z']);

    $next = app(QueuePost::class)->handle($this->user, $this->draft($this->user, $this->team, [$this->a]));

    expect($this->target($next)->slot_at->toIso8601ZuluString())->toBe('2026-11-18T12:30:00Z');

    // And the first one goes back into the queue behind it.
    $again = app(QueuePost::class)->handle($this->user, $post->fresh());

    expect($this->target($again)->slot_at->toIso8601ZuluString())->toBe('2026-11-19T01:00:00Z');
});

it('frees the slot when the post is moved to another time, deleted, or fails', function () {
    slots($this->a, [[3, '20:30'], [4, '09:00'], [5, '09:00']]);

    $moved = app(QueuePost::class)->handle($this->user, $this->draft($this->user, $this->team, [$this->a]));
    $deleted = app(QueuePost::class)->handle($this->user, $this->draft($this->user, $this->team, [$this->a]));
    $failed = app(QueuePost::class)->handle($this->user, $this->draft($this->user, $this->team, [$this->a]));

    expect(upcoming($this->a, 1))->toBe(['2026-11-25T12:30:00Z']);

    // Dragged to another time on the calendar: out of the queue.
    $moved = app(ReschedulePost::class)->handle($this->user, $moved, '2026-11-22T15:00');

    expect($this->target($moved)->slot_at)->toBeNull()
        ->and($moved->schedule_mode)->toBe('at')
        ->and(upcoming($this->a, 1))->toBe(['2026-11-18T12:30:00Z']);

    app(DeletePost::class)->handle($this->user, $deleted);

    expect(upcoming($this->a, 2))->toBe(['2026-11-18T12:30:00Z', '2026-11-19T01:00:00Z']);

    // The engine gave up on it: a failed target no longer holds its slot.
    PostTarget::query()->where('post_id', $failed->id)->update(['status' => PostTargetStatus::Failed->value]);
    app(SettlePost::class)->handle($failed);

    expect(upcoming($this->a, 3))->toBe(['2026-11-18T12:30:00Z', '2026-11-19T01:00:00Z', '2026-11-20T01:00:00Z']);
});

it('keeps a published post in its slot', function () {
    slots($this->a, [[3, '20:30'], [4, '09:00']]);

    $post = app(QueuePost::class)->handle($this->user, $this->draft($this->user, $this->team, [$this->a]));

    PostTarget::query()->where('post_id', $post->id)->update(['status' => PostTargetStatus::Published->value, 'published_at' => now()]);

    expect(upcoming($this->a, 1))->toBe(['2026-11-19T01:00:00Z']);
});

/*
| Pausing a channel
*/
it('still hands out slots while the channel is paused; the posts wait for it', function () {
    slots($this->a, [[3, '20:30'], [4, '09:00']]);

    app(SetChannelPaused::class)->handle($this->a, true);

    $post = app(QueuePost::class)->handle($this->user, $this->draft($this->user, $this->team, [$this->a->fresh()]));
    $target = $this->target($post);

    expect($target->status)->toBe(PostTargetStatus::Scheduled)
        ->and($target->slot_at->toIso8601ZuluString())->toBe('2026-11-18T12:30:00Z')
        ->and($target->hold_reason)->toBe(HoldReason::ChannelPaused)
        ->and($target->due_at)->toBeNull()
        // The held post keeps its slot: the next one goes behind it.
        ->and(upcoming($this->a, 1))->toBe(['2026-11-19T01:00:00Z']);
});

/*
| The slot editor
*/
it('replaces a channel\'s slots and leaves queued posts where they are', function () {
    slots($this->a, [[3, '20:30']]);

    $post = app(QueuePost::class)->handle($this->user, $this->draft($this->user, $this->team, [$this->a]));

    $saved = app(UpdateQueueSlots::class)->handle($this->user, $this->a, [
        ['weekday' => 5, 'time' => '18:00'],
        ['weekday' => 1, 'time' => '08:15'],
    ]);

    expect($saved)->toBe([['weekday' => 1, 'time' => '08:15'], ['weekday' => 5, 'time' => '18:00']])
        ->and($this->target($post)->slot_at->toIso8601ZuluString())->toBe('2026-11-18T12:30:00Z')
        ->and($this->target($post)->status)->toBe(PostTargetStatus::Scheduled)
        ->and(upcoming($this->a, 1))->toBe(['2026-11-20T10:00:00Z'])
        ->and(auditEntry('channel.queue_slots_updated')->changes['slots'])->toBe(['from' => 1, 'to' => 2]);

    // An empty list clears the queue.
    expect(app(UpdateQueueSlots::class)->handle($this->user, $this->a, []))->toBe([])
        ->and(upcoming($this->a, 1))->toBe([]);
});

it('refuses the same slot twice and times that are not times', function () {
    $update = fn (array $slots) => app(UpdateQueueSlots::class)->handle($this->user, $this->a, $slots);

    expect(fn () => $update([['weekday' => 1, 'time' => '09:00'], ['weekday' => 1, 'time' => '09:00']]))->toThrow(ValidationException::class);
    expect(fn () => $update([['weekday' => 8, 'time' => '09:00']]))->toThrow(ValidationException::class);
    expect(fn () => $update([['weekday' => 1, 'time' => '24:00']]))->toThrow(ValidationException::class);
    expect(QueueSlot::query()->count())->toBe(0);
});

/*
| HTTP
*/
it('serves the slot editor and the composer over JSON', function () {
    $this->actingAs($this->user);
    $base = '/app/channels';

    $this->putJson("{$base}/{$this->a->id}/queue-slots", ['slots' => [
        ['weekday' => 3, 'time' => '20:30'],
        ['weekday' => 5, 'time' => '12:15'],
    ]])->assertOk()
        ->assertJsonPath('channel_id', $this->a->id)
        ->assertJsonPath('timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('slots', [['weekday' => 3, 'time' => '20:30'], ['weekday' => 5, 'time' => '12:15']])
        ->assertJsonPath('waiting', 0)
        ->assertJsonPath('can.update', true);

    $post = $this->draft($this->user, $this->team, [$this->a]);

    $this->postJson("/app/posts/{$post->id}/queue")->assertOk()
        ->assertJsonPath('post.status', 'scheduled')
        ->assertJsonPath('post.schedule.mode', 'queue')
        ->assertJsonPath('post.targets.0.slot_at', '2026-11-18T12:30:00+00:00')
        ->assertJsonPath('post.targets.0.scheduled_at', '2026-11-18T12:30:00+00:00');

    $this->getJson("{$base}/{$this->a->id}/queue-slots")->assertOk()
        ->assertJsonPath('waiting', 1)
        ->assertJsonPath('next.0.at', '2026-11-20T04:15:00+00:00')
        ->assertJsonPath('next.0.local_time', '2026-11-20T12:15:00+08:00');

    $this->getJson("{$base}/{$this->a->id}/queue-slots/next?count=2")->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.1.at', '2026-11-25T12:30:00+00:00');

    // What the composer shows before "Add to queue": each picked channel's next slot, or that it has none.
    $this->getJson("{$base}/queue/preview?channels={$this->a->id},{$this->b->id}")->assertOk()
        ->assertJsonPath('timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('data.0', ['channel_id' => $this->a->id, 'slots' => 2, 'next' => ['at' => '2026-11-20T04:15:00+00:00', 'local_time' => '2026-11-20T12:15:00+08:00']])
        ->assertJsonPath('data.1', ['channel_id' => $this->b->id, 'slots' => 0, 'next' => null]);

    $this->getJson("{$base}/{$this->b->id}/queue-slots/next")->assertStatus(409)->assertJsonPath('code', 'no_queue_slots');

    // Adding to the queue of a channel without slots says which channel.
    $other = $this->draft($this->user, $this->team, [$this->b]);

    $this->postJson("/app/posts/{$other->id}/queue")->assertStatus(409)
        ->assertJsonPath('code', 'no_queue_slots')
        ->assertJsonPath('channel_ids', [$this->b->id]);

    $this->putJson("{$base}/{$this->a->id}/queue-slots", ['slots' => [['weekday' => 3, 'time' => '9am']]])->assertStatus(422);
});

it('lets viewers see slots but only editors and up change them', function () {
    slots($this->a, [[3, '20:30']]);
    $url = "/app/channels/{$this->a->id}/queue-slots";

    foreach ([TeamRole::Viewer, TeamRole::Contributor] as $role) {
        $this->actingAs($this->member($this->team, $role));

        $this->getJson($url)->assertOk()->assertJsonPath('can.update', false);
        $this->putJson($url, ['slots' => []])->assertForbidden();
    }

    $this->actingAs($this->member($this->team, TeamRole::Editor));
    $this->putJson($url, ['slots' => []])->assertOk();
});

it('keeps one workspace out of another workspace\'s queues', function () {
    slots($this->a, [[3, '20:30']]);

    [$stranger, $theirs] = $this->workspace();
    $this->actingAs($stranger);

    // Through their own workspace, and through ours.
    $this->getJson("/app/channels/{$this->a->id}/queue-slots")->assertNotFound();
    $this->putJson("/app/channels/{$this->a->id}/queue-slots", ['slots' => []])->assertNotFound();
    $this->getJson("/app/channels/queue/preview?channels={$this->a->id}")->assertOk()->assertJsonPath('data', []);
    $this->getJson("/app/channels/{$this->a->id}/queue-slots?workspace={$this->team->slug}")->assertForbidden();

    $post = $this->draft($this->user, $this->team, [$this->a]);
    $this->postJson("/app/posts/{$post->id}/queue")->assertNotFound();

    expect(QueueSlot::query()->count())->toBe(1)
        ->and(Post::query()->whereKey($post->id)->value('status'))->toBe(PostStatus::Draft);
});
