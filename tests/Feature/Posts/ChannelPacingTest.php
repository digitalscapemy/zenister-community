<?php

use App\Actions\Engine\ChannelPublishLock;
use App\Actions\Engine\ClaimDueTargets;
use App\Actions\Engine\PublishTarget;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Runtime\StepResult;
use App\Enums\HoldReason;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Events\Posts\PostTargetHeld;
use App\Jobs\DispatchChannelTargetsJob;
use App\Models\Post;
use App\Models\PublishAttempt;
use App\Posts\PublishingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

/*
|--------------------------------------------------------------------------
| One channel, one post at a time; a gap between posts; caps per hour and day
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 09:00:00', 'UTC'));

    [$this->user, $this->team] = $this->workspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
    $this->locks = app(ChannelPublishLock::class);

    config(['publishing.jitter' => 0]);

    // A post that is due right now.
    $this->due = function (?array $channels = null): Post {
        $post = $this->scheduled($this->user, $this->team, $channels ?? [$this->channel]);
        $this->makeDue($post);

        return $post;
    };

    // Switch pacing on for the scripted platform ("x"), with exactly these numbers.
    $this->pace = function (int $gap = 0, ?int $hour = null, ?int $day = null): void {
        config([
            'publishing.pacing' => true,
            'publishing.min_gap' => ['default' => 0, 'platforms' => ['x' => $gap]],
            'publishing.caps' => ['default' => ['hour' => null, 'day' => null], 'platforms' => ['x' => ['hour' => $hour, 'day' => $day]]],
        ]);
    };

    $this->attempts = fn (Post $post): int => PublishAttempt::query()->where('post_target_id', $this->target($post)->id)->count();
});

/*
| The per-channel publish lock
*/
it('waits when another worker is publishing to the channel, without using an attempt', function () {
    Event::fake([PostTargetHeld::class]);

    $post = ($this->due)();

    // Another worker is in the middle of a post for this channel.
    $other = $this->locks->acquire($this->channel->id);

    expect($this->tick())->toBe(1);

    $target = $this->target($post);

    expect($this->fake->calls)->toBe([])
        ->and($target->status)->toBe(PostTargetStatus::Scheduled)
        ->and($target->hold_reason)->toBe(HoldReason::ChannelBusy)
        ->and($target->due_at->toIso8601String())->toBe(now()->addSeconds(60)->toIso8601String())
        ->and($target->attempts)->toBe(0)
        ->and($target->lease_token)->toBeNull()
        ->and(($this->attempts)($post))->toBe(0)
        ->and($post->fresh()->status)->toBe(PostStatus::Scheduled)
        // The other worker's lock is untouched.
        ->and($this->locks->held($this->channel->id))->toBeTrue();

    // A wait of seconds is nobody's news: no event, so no webhook and no notification.
    Event::assertNotDispatched(PostTargetHeld::class);

    // It is not claimed again before its time.
    expect($this->tick())->toBe(0);

    $this->locks->release($this->channel->id, (string) $other);
    $this->travel(61)->seconds();

    expect($this->tick())->toBe(1)
        ->and($this->target($post)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($post)->hold_reason)->toBeNull()
        ->and($this->fake->calls)->toBe(['publish'])
        ->and(($this->attempts)($post))->toBe(1);
});

it('does not hold a channel back for the posts of another channel', function () {
    $second = $this->fakeChannel($this->team, ['name' => 'Grace on X']);
    $post = ($this->due)([$this->channel, $second]);

    $this->locks->acquire($this->channel->id);
    $this->tick();

    expect($this->target($post, $this->channel)->hold_reason)->toBe(HoldReason::ChannelBusy)
        ->and($this->target($post, $second)->status)->toBe(PostTargetStatus::Published);
});

it('lets go of the channel when the run ends, however it ends', function (Closure $script, PostTargetStatus $ends) {
    $post = ($this->due)();
    $script($this->fake);

    $this->tick();

    expect($this->target($post)->status)->toBe($ends)
        ->and($this->locks->held($this->channel->id))->toBeFalse()
        ->and(DB::table('channels')->where('id', $this->channel->id)->value('publish_lock_token'))->toBeNull();
})->with([
    'published' => [fn ($fake) => null, PostTargetStatus::Published],
    'the platform refused' => [fn ($fake) => $fake->on('publish', new PermanentError('No.', 'content_rejected')), PostTargetStatus::Failed],
    'the platform is still processing' => [fn ($fake) => $fake->on('publish', StepResult::wait(30)), PostTargetStatus::Processing],
    'our own code threw' => [fn ($fake) => $fake->on('publish', new RuntimeException('boom')), PostTargetStatus::Retrying],
]);

it('takes over the lock of a worker that died once its lease has run out', function () {
    $post = ($this->due)();

    // A worker took the channel and was killed: nobody ever releases.
    $this->locks->acquire($this->channel->id);

    $this->tick();
    expect($this->target($post)->hold_reason)->toBe(HoldReason::ChannelBusy);

    $this->travel(PublishingPolicy::channelLockSeconds() + 1)->seconds();

    expect($this->tick())->toBe(1)->and($this->target($post)->status)->toBe(PostTargetStatus::Published);
});

it('wakes the post that waited as soon as the one before it is done', function () {
    $first = ($this->due)();
    $second = $this->scheduled($this->user, $this->team, [$this->channel]);

    // While the first post is at the platform, a second worker picks up another post of the same channel.
    $this->fake->on('publish', function () use ($second) {
        $this->makeDue($second);
        [$claim] = app(ClaimDueTargets::class)->handle(postId: $second->id);
        app(PublishTarget::class)->handle($claim['id'], $claim['lease_token']);

        expect($this->target($second)->hold_reason)->toBe(HoldReason::ChannelBusy)
            ->and($this->fake->count('publish'))->toBe(1);

        return null;
    });

    // The queue is synchronous here: the wake-up job runs the second post right after the first.
    $this->tick();

    expect($this->target($first)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($second)->status)->toBe(PostTargetStatus::Published)
        ->and($this->fake->calls)->toBe(['publish', 'publish'])
        ->and($this->target($second)->attempts)->toBe(0)
        ->and(($this->attempts)($second))->toBe(1)
        ->and($this->locks->held($this->channel->id))->toBeFalse();
});

it('queues the wake-up for the channel, at the moment the gap allows', function () {
    ($this->pace)(gap: 30);

    $first = ($this->due)();
    $second = $this->scheduled($this->user, $this->team, [$this->channel]);

    $this->fake->on('publish', function () use ($second) {
        $this->makeDue($second);
        [$claim] = app(ClaimDueTargets::class)->handle(postId: $second->id);
        app(PublishTarget::class)->handle($claim['id'], $claim['lease_token']);

        Queue::fake();

        return null;
    });

    $this->tick();

    // Published just now: the next one is due when the gap is over, not a minute later.
    expect($this->target($second)->hold_reason)->toBe(HoldReason::ChannelBusy)
        ->and($this->target($second)->due_at->toIso8601String())->toBe(now()->addSeconds(30)->toIso8601String());

    Queue::assertPushed(DispatchChannelTargetsJob::class, fn (DispatchChannelTargetsJob $job) => $job->channelId === $this->channel->id
        && $job->delay->toIso8601String() === now()->addSeconds(30)->toIso8601String());
});

/*
| The gap between two posts of a channel
*/
it('keeps a gap between two posts of one channel', function () {
    ($this->pace)(gap: 30);

    $first = ($this->due)();
    $this->tick();
    expect($this->target($first)->status)->toBe(PostTargetStatus::Published);

    $this->travel(10)->seconds();

    $second = ($this->due)();
    $this->tick();

    $target = $this->target($second);

    expect($target->status)->toBe(PostTargetStatus::Scheduled)
        ->and($target->hold_reason)->toBe(HoldReason::ChannelBusy)
        // 30 seconds after the first went out, which was 10 seconds ago.
        ->and($target->due_at->toIso8601String())->toBe(now()->addSeconds(20)->toIso8601String())
        ->and($target->attempts)->toBe(0)
        ->and(($this->attempts)($second))->toBe(0)
        ->and($this->fake->count('publish'))->toBe(1);

    $this->travel(19)->seconds();
    expect($this->tick())->toBe(0);

    $this->travel(1)->seconds();
    expect($this->tick())->toBe(1)
        ->and($this->target($second)->status)->toBe(PostTargetStatus::Published)
        ->and($this->fake->count('publish'))->toBe(2);
});

it('reads the gap per platform, with a default', function () {
    config(['publishing.pacing' => true, 'publishing.min_gap' => ['default' => 10, 'platforms' => ['instagram' => 20, 'wordpress' => 0]]]);

    expect(PublishingPolicy::minGap('instagram'))->toBe(20)
        ->and(PublishingPolicy::minGap('wordpress'))->toBe(0)
        ->and(PublishingPolicy::minGap('x'))->toBe(10);

    config(['publishing.pacing' => false]);

    expect(PublishingPolicy::minGap('instagram'))->toBe(0)
        ->and(PublishingPolicy::caps('instagram'))->toBe(['hour' => null, 'day' => null]);
});

it('does not make a post the platform is already processing wait for the gap', function () {
    ($this->pace)(gap: 30);

    // The first post is handed to the platform, which wants time to process it.
    $video = ($this->due)();
    $this->fake->on('publish', StepResult::wait(5));
    $this->tick();
    expect($this->target($video)->status)->toBe(PostTargetStatus::Processing);

    // Meanwhile another post goes out on the same channel.
    $other = ($this->due)();
    $this->tick();
    expect($this->target($other)->status)->toBe(PostTargetStatus::Published);

    // The poll comes 5 seconds later, inside the gap: the post is under way and is not held up.
    $this->travel(5)->seconds();
    $this->tick();

    expect($this->target($video)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($video)->hold_reason)->toBeNull();
});

/*
| Caps per hour and per day
*/
it('holds a post over the hourly cap and lets it go by itself when there is room', function () {
    ($this->pace)(hour: 2);
    Event::fake([PostTargetHeld::class]);

    $first = ($this->due)();
    $this->tick();
    $firstAt = CarbonImmutable::now();

    $this->travel(10)->minutes();
    $second = ($this->due)();
    $this->tick();

    $this->travel(10)->minutes();
    $third = ($this->due)();
    $this->tick();

    $target = $this->target($third);

    expect($this->target($first)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($second)->status)->toBe(PostTargetStatus::Published)
        // Held, not failed: no attempt was used and the platform was not called.
        ->and($target->status)->toBe(PostTargetStatus::Scheduled)
        ->and($target->hold_reason)->toBe(HoldReason::ChannelCapReached)
        ->and($target->error_code)->toBeNull()
        ->and($target->attempts)->toBe(0)
        ->and(($this->attempts)($third))->toBe(0)
        ->and($this->fake->count('publish'))->toBe(2)
        // Room opens when the first post is an hour old.
        ->and($target->due_at->toIso8601String())->toBe($firstAt->addHour()->toIso8601String())
        ->and($third->fresh()->status)->toBe(PostStatus::Scheduled);

    // This one is told: it can last an hour.
    Event::assertDispatched(PostTargetHeld::class, 1);

    // The reason is shown on the post, in plain words.
    $this->actingAs($this->user)->getJson("/app/posts/{$third->id}")
        ->assertJsonPath('post.targets.0.held', true)
        ->assertJsonPath('post.targets.0.hold.reason', 'channel_cap_reached')
        ->assertJsonPath('post.targets.0.hold.message', 'Ada on X has reached the number of posts we send to X in an hour or a day. This post will go out as soon as there is room.');

    $this->travel(39)->minutes();
    expect($this->tick())->toBe(0);

    $this->travel(2)->minutes();
    expect($this->tick())->toBe(1)
        ->and($this->target($third)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($third)->hold_reason)->toBeNull();
});

it('holds a post over the daily cap until the oldest post of the day is a day old', function () {
    ($this->pace)(day: 1);

    $first = ($this->due)();
    $this->tick();
    $firstAt = CarbonImmutable::now();

    $this->travel(5)->hours();
    $second = ($this->due)();
    $this->tick();

    expect($this->target($second)->hold_reason)->toBe(HoldReason::ChannelCapReached)
        ->and($this->target($second)->due_at->toIso8601String())->toBe($firstAt->addDay()->toIso8601String());

    $this->travelTo($firstAt->addDay()->addSecond());

    expect($this->tick())->toBe(1)->and($this->target($second)->status)->toBe(PostTargetStatus::Published);
});

it('counts a cap per channel, not per workspace', function () {
    ($this->pace)(hour: 1);

    $second = $this->fakeChannel($this->team, ['name' => 'Grace on X']);

    $post = ($this->due)([$this->channel, $second]);
    $this->tick();

    expect($this->target($post, $this->channel)->status)->toBe(PostTargetStatus::Published)
        ->and($this->target($post, $second)->status)->toBe(PostTargetStatus::Published);

    $again = ($this->due)([$second]);
    $this->tick();

    expect($this->target($again)->hold_reason)->toBe(HoldReason::ChannelCapReached);
});

it('reads caps per platform, with a default and "no cap"', function () {
    config(['publishing.pacing' => true, 'publishing.caps' => [
        'default' => ['hour' => 60, 'day' => null],
        'platforms' => ['instagram' => ['hour' => null, 'day' => 50], 'threads' => ['day' => 250]],
    ]]);

    expect(PublishingPolicy::caps('instagram'))->toBe(['hour' => null, 'day' => 50])
        // What a platform does not say comes from the default.
        ->and(PublishingPolicy::caps('threads'))->toBe(['hour' => 60, 'day' => 250])
        ->and(PublishingPolicy::caps('mastodon'))->toBe(['hour' => 60, 'day' => null]);
});

it('ships with a gap, a lock that outlives the publish job, and caps for the platforms that document one', function () {
    $config = require base_path('config/publishing.php');

    expect($config['min_gap']['default'])->toBeGreaterThan(0)
        ->and($config['caps']['platforms'])->toHaveKeys(['instagram', 'threads', 'tiktok'])
        ->and($config['channel_lock']['seconds'])->toBeGreaterThan(80);
});

/*
| How long a platform may process media
*/
it('gives slow platforms longer to process media, and the rest the general wait', function () {
    config(['publishing.max_processing_wait' => 1800, 'publishing.processing_wait' => ['tiktok' => 21600, 'youtube' => 7200]]);

    expect(PublishingPolicy::maxProcessingWait('tiktok'))->toBe(21600)
        ->and(PublishingPolicy::maxProcessingWait('youtube'))->toBe(7200)
        ->and(PublishingPolicy::maxProcessingWait('mastodon'))->toBe(1800)
        ->and(PublishingPolicy::maxProcessingWait())->toBe(1800);
});

it('waits for a slow platform as long as its own number says, then fails the post', function () {
    // The scripted platform stands in for "x": give it two hours.
    config(['publishing.max_processing_wait' => 1800, 'publishing.processing_wait' => ['x' => 7200]]);

    $post = ($this->due)();
    $this->fake->on('publish', StepResult::wait(3000), StepResult::wait(3000), StepResult::wait(3000), StepResult::wait(3000));

    $this->tick();

    // 50 and 100 minutes in: past the general 30 minutes, inside this platform's two hours.
    foreach ([1, 2] as $poll) {
        $this->travel(3000)->seconds();
        $this->tick();

        expect($this->target($post)->status)->toBe(PostTargetStatus::Processing);
    }

    // 150 minutes in: over.
    $this->travel(3000)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Failed)
        ->and($this->target($post)->error_code)->toBe('media_processing_timeout');
});

it('still fails after the general wait on a platform without a number of its own', function () {
    config(['publishing.max_processing_wait' => 1800, 'publishing.processing_wait' => ['tiktok' => 21600]]);

    $post = ($this->due)();
    $this->fake->on('publish', StepResult::wait(1000), StepResult::wait(1000), StepResult::wait(1000));

    $this->tick();
    $this->travel(1000)->seconds();
    $this->tick();
    expect($this->target($post)->status)->toBe(PostTargetStatus::Processing);

    $this->travel(1000)->seconds();
    $this->tick();

    expect($this->target($post)->status)->toBe(PostTargetStatus::Failed)
        ->and($this->target($post)->error_code)->toBe('media_processing_timeout');
});
