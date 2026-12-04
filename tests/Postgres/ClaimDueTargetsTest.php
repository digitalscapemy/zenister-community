<?php

use App\Actions\Engine\ChannelPublishLock;
use App\Actions\Engine\ClaimDueTargets;
use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Team;
use Illuminate\Support\Facades\DB;
use Tests\Postgres\PostgresTestDatabase;

/*
|--------------------------------------------------------------------------
| The claim, on Postgres
|--------------------------------------------------------------------------
|
| The rest of the suite runs on SQLite, where ClaimDueTargets takes its
| portable path. These run the `FOR UPDATE SKIP LOCKED` statement itself,
| with two sessions standing in for two dispatchers. See UsesPostgres for
| the database they use and how to run them.
|
*/

beforeEach(function () {
    $this->team = Team::factory()->create();
    $this->channel = Channel::factory()->platform('x')->create(['team_id' => $this->team->id]);

    /**
     * A target as the engine would find it, of a post of its own (a post
     * has one target per channel). Scheduled and due a minute ago unless
     * told otherwise.
     */
    $this->target = function (array $attributes = [], ?Channel $channel = null, ?Post $post = null): PostTarget {
        $post ??= Post::factory()->create(['team_id' => $this->team->id]);
        $target = PostTarget::factory()->for($post)->for($channel ?? $this->channel)->create();

        DB::table('post_targets')->where('id', $target->id)->update([
            'status' => PostTargetStatus::Scheduled->value,
            'scheduled_at' => now()->subMinute(),
            'due_at' => now()->subMinute(),
            ...$attributes,
        ]);

        return $target->refresh();
    };

    $this->claim = fn (...$arguments): array => app(ClaimDueTargets::class)->handle(...$arguments);

    $this->ids = fn (array $claimed): array => collect($claimed)->pluck('id')->sort()->values()->all();
});

it('is really talking to Postgres, on a database of its own', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql')
        ->and((string) DB::scalar('select current_database()'))->toEndWith('_testing')
        ->and((string) DB::connection(PostgresTestDatabase::SECOND_CONNECTION)->scalar('select current_database()'))->toEndWith('_testing');
});

it('claims what is due with one statement and gives each target a lease', function () {
    $scheduled = ($this->target)();
    $retrying = ($this->target)(['status' => PostTargetStatus::Retrying->value]);
    $processing = ($this->target)(['status' => PostTargetStatus::Processing->value]);
    $later = ($this->target)(['due_at' => now()->addHour()]);
    $draft = ($this->target)(['status' => PostTargetStatus::Draft->value, 'due_at' => null]);
    $published = ($this->target)(['status' => PostTargetStatus::Published->value, 'due_at' => null]);

    $claimed = ($this->claim)();

    expect(($this->ids)($claimed))->toBe(collect([$scheduled->id, $retrying->id, $processing->id])->sort()->values()->all());

    foreach ($claimed as $claim) {
        $row = PostTarget::query()->findOrFail($claim['id']);

        expect($claim['lease_token'])->toMatch('/^[0-9a-f-]{36}$/')
            ->and($row->lease_token)->toBe($claim['lease_token'])
            ->and($row->status)->toBe(PostTargetStatus::Queued)
            ->and($row->lease_expires_at->isFuture())->toBeTrue()
            ->and($row->claimed_at)->not->toBeNull();
    }

    expect(collect($claimed)->pluck('lease_token')->unique())->toHaveCount(3)
        ->and($later->refresh()->status)->toBe(PostTargetStatus::Scheduled)
        ->and($draft->refresh()->status)->toBe(PostTargetStatus::Draft)
        ->and($published->refresh()->status)->toBe(PostTargetStatus::Published)
        // Nothing is left: a second claim finds no row.
        ->and(($this->claim)())->toBe([]);
});

it('never gives the same target to two claimers at the same moment', function () {
    $targets = collect(range(1, 6))->map(fn () => ($this->target)());

    // The first dispatcher is in the middle of its claim: its rows are locked, nothing is committed yet.
    DB::connection(PostgresTestDatabase::CONNECTION)->beginTransaction();
    $first = ($this->claim)(limit: 3);

    // The second one comes at that very moment. If it waited for the locked rows this would hang;
    // the timeout turns a wait into a failure.
    $second = $this->asOtherWorker(function () {
        DB::statement("set lock_timeout = '2s'");

        return ($this->claim)(limit: 10);
    });

    DB::connection(PostgresTestDatabase::CONNECTION)->commit();

    expect($first)->toHaveCount(3)
        ->and($second)->toHaveCount(3)
        ->and(array_intersect(($this->ids)($first), ($this->ids)($second)))->toBe([])
        ->and(($this->ids)([...$first, ...$second]))->toBe($targets->pluck('id')->sort()->values()->all())
        // Each row carries the lease of the one who claimed it.
        ->and(PostTarget::query()->whereIn('lease_token', collect([...$first, ...$second])->pluck('lease_token'))->count())->toBe(6)
        ->and(($this->claim)())->toBe([])
        ->and($this->asOtherWorker(fn () => ($this->claim)()))->toBe([]);
});

it('hands every target out exactly once when two claimers take turns', function () {
    $targets = collect(range(1, 9))->map(fn () => ($this->target)());
    $seen = [];

    do {
        $batch = [
            ...($this->claim)(limit: 2),
            ...$this->asOtherWorker(fn () => ($this->claim)(limit: 2)),
        ];

        $seen = [...$seen, ...array_column($batch, 'id')];
    } while ($batch !== []);

    expect($seen)->toHaveCount(9)
        ->and(array_unique($seen))->toHaveCount(9)
        ->and(collect($seen)->sort()->values()->all())->toBe($targets->pluck('id')->sort()->values()->all());
});

it('leaves a target claimable when the claimer that locked it gives up', function () {
    $target = ($this->target)();

    DB::connection(PostgresTestDatabase::CONNECTION)->beginTransaction();
    expect(($this->claim)())->toHaveCount(1);

    // Skipped by the other one while it is locked...
    expect($this->asOtherWorker(fn () => ($this->claim)()))->toBe([]);

    DB::connection(PostgresTestDatabase::CONNECTION)->rollBack();

    // ...and still due after the first one died without committing.
    $again = $this->asOtherWorker(fn () => ($this->claim)());

    expect($again)->toHaveCount(1)->and($again[0]['id'])->toBe($target->id);
});

it('claims a target again when its lease ran out, with a new token', function () {
    $lostJob = ($this->target)(['status' => PostTargetStatus::Queued->value, 'due_at' => now()->subMinutes(5), 'lease_token' => '11111111-1111-4111-8111-111111111111', 'lease_expires_at' => now()->subSecond()]);
    $deadWorker = ($this->target)(['status' => PostTargetStatus::Publishing->value, 'due_at' => now()->subMinutes(5), 'lease_token' => '22222222-2222-4222-8222-222222222222', 'lease_expires_at' => now()->subMinute()]);
    $alive = ($this->target)(['status' => PostTargetStatus::Publishing->value, 'due_at' => now()->subMinutes(5), 'lease_token' => '33333333-3333-4333-8333-333333333333', 'lease_expires_at' => now()->addMinute()]);

    $claimed = ($this->claim)();

    expect(($this->ids)($claimed))->toBe(collect([$lostJob->id, $deadWorker->id])->sort()->values()->all())
        ->and($lostJob->refresh()->lease_token)->not->toBe('11111111-1111-4111-8111-111111111111')
        ->and($deadWorker->refresh()->status)->toBe(PostTargetStatus::Queued)
        ->and($deadWorker->lease_token)->not->toBe('22222222-2222-4222-8222-222222222222')
        // A worker that is still on it keeps it.
        ->and($alive->refresh()->status)->toBe(PostTargetStatus::Publishing)
        ->and($alive->lease_token)->toBe('33333333-3333-4333-8333-333333333333');
});

it('respects holds: a held target is not claimed until its hold is over', function () {
    // Waiting for the channel or the plan: no time is known, `due_at` is empty.
    $paused = ($this->target)(['hold_reason' => HoldReason::ChannelPaused->value, 'held_at' => now(), 'due_at' => null]);
    $overPlan = ($this->target)(['hold_reason' => HoldReason::PlanPostLimit->value, 'held_at' => now(), 'due_at' => null]);
    // Waiting for a time that has not come.
    $rateLimited = ($this->target)(['hold_reason' => HoldReason::RateLimited->value, 'held_at' => now(), 'due_at' => now()->addMinutes(10)]);
    $capped = ($this->target)(['hold_reason' => HoldReason::ChannelCapReached->value, 'held_at' => now(), 'due_at' => now()->addHour()]);

    expect(($this->claim)())->toBe([]);

    $this->travel(11)->minutes();

    // The rate limit is over; the cap, the pause and the plan are not.
    expect(($this->ids)(($this->claim)()))->toBe([$rateLimited->id])
        ->and($paused->refresh()->status)->toBe(PostTargetStatus::Scheduled)
        ->and($paused->hold_reason)->toBe(HoldReason::ChannelPaused)
        ->and($overPlan->refresh()->hold_reason)->toBe(HoldReason::PlanPostLimit)
        ->and($capped->refresh()->status)->toBe(PostTargetStatus::Scheduled);

    // Released the way TargetHolds does it: the reason goes, a time comes back.
    DB::table('post_targets')->where('id', $paused->id)->update(['hold_reason' => null, 'held_at' => null, 'due_at' => now()]);

    expect(($this->ids)(($this->claim)()))->toBe([$paused->id]);
});

it('takes the oldest first and no more than the limit', function () {
    $newest = ($this->target)(['due_at' => now()->subMinute()]);
    $oldest = ($this->target)(['due_at' => now()->subHour()]);
    $middle = ($this->target)(['due_at' => now()->subMinutes(10)]);

    expect(($this->ids)(($this->claim)(limit: 2)))->toBe(collect([$oldest->id, $middle->id])->sort()->values()->all())
        ->and(($this->ids)(($this->claim)(limit: 2)))->toBe([$newest->id]);
});

it('claims only one post or one channel when asked to', function () {
    $otherChannel = Channel::factory()->platform('x')->create(['team_id' => $this->team->id]);
    $otherPost = Post::factory()->create(['team_id' => $this->team->id]);

    $here = ($this->target)();
    $otherChannelTarget = ($this->target)([], $otherChannel);
    $otherPostTarget = ($this->target)([], null, $otherPost);

    expect(($this->ids)(($this->claim)(postId: $otherPost->id)))->toBe([$otherPostTarget->id])
        ->and(($this->ids)(($this->claim)(channelId: $otherChannel->id)))->toBe([$otherChannelTarget->id])
        ->and(($this->ids)(($this->claim)()))->toBe([$here->id]);
});

it('lets one worker at a time have a channel, and takes over a lock that ran out', function () {
    $locks = app(ChannelPublishLock::class);

    $mine = $locks->acquire($this->channel->id);

    expect($mine)->not->toBeNull()
        // The other worker asks at the same moment, on its own session.
        ->and($this->asOtherWorker(fn () => $locks->acquire($this->channel->id)))->toBeNull()
        ->and($locks->held($this->channel->id))->toBeTrue();

    // The first worker died: nobody releases. The lease runs out by itself.
    $this->travel(config('publishing.channel_lock.seconds') + 1)->seconds();

    $theirs = $this->asOtherWorker(fn () => $locks->acquire($this->channel->id));

    expect($theirs)->not->toBeNull()->and($theirs)->not->toBe($mine);

    // The dead worker's late release must not free the lock of the one who took over.
    $locks->release($this->channel->id, (string) $mine);
    expect($locks->held($this->channel->id))->toBeTrue();

    $locks->release($this->channel->id, (string) $theirs);
    expect($locks->held($this->channel->id))->toBeFalse()
        ->and($locks->acquire($this->channel->id))->not->toBeNull();
});
