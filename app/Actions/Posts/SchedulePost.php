<?php

namespace App\Actions\Posts;

use App\Actions\Engine\DispatchDueTargets;
use App\Actions\Engine\SettlePost;
use App\Actions\Engine\TargetHolds;
use App\Audit\Audit;
use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Events\Posts\PostScheduled;
use App\Exceptions\PlanLimitReached;
use App\Exceptions\Posts\InvalidPostState;
use App\Exceptions\Posts\PostValidationFailed;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Team;
use App\Models\User;
use App\Posts\PostAccess;
use App\Posts\PostQuota;
use App\Posts\PostValidator;
use App\Posts\ScheduleTime;
use App\Posts\SlotAllocator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Give a post its time: draft targets become scheduled, and targets that
 * are already scheduled move to the new time. "Publish now" is the same
 * path with the time set to now (docs/ARCHITECTURE.md section 3.2).
 *
 * In order: permission, validation against every channel (refused with the
 * report when something does not fit), one reservation per target against
 * the month it falls in, then the targets are written. No job is queued
 * here: the dispatcher picks up whatever is due.
 */
class SchedulePost
{
    public const MODE_AT = 'at';

    public const MODE_NOW = 'now';

    public const MODE_QUEUE = 'queue';

    public function __construct(
        private PostValidator $validator,
        private PostQuota $quota,
        private TargetHolds $holds,
        private SettlePost $settle,
        private DispatchDueTargets $dispatch,
        private SlotAllocator $slots,
    ) {}

    /**
     * @param  string|null  $at  A wall clock time in `$timezone` ("2026-12-01T09:00") or an exact instant ("...Z"). Null = now.
     * @param  string|null  $timezone  IANA name; default: the workspace's.
     * @param  string|null  $targetId  Only this target (a channel's own time).
     * @param  bool  $queue  Each target takes the next free queue slot of its channel; `$at` is ignored. See QueuePost.
     *
     * @throws AuthorizationException|ValidationException|InvalidPostState|PostValidationFailed|PlanLimitReached
     */
    public function handle(User $actor, Post $post, ?string $at = null, ?string $timezone = null, ?string $targetId = null, bool $queue = false): Post
    {
        $team = $post->team;
        $access = PostAccess::for($actor, $team);
        $access->authorize($access->owns($post) && $access->canPublish());

        $timezone = ScheduleTime::zone($team, $timezone);
        $mode = $queue ? self::MODE_QUEUE : ($at === null ? self::MODE_NOW : self::MODE_AT);
        $time = $at === null || $queue ? CarbonImmutable::now() : ScheduleTime::resolve($at, $timezone);

        if ($mode === self::MODE_AT && $time->isBefore(CarbonImmutable::now()->subMinute())) {
            throw ValidationException::withMessages(['at' => 'That time has already passed.']);
        }

        $post = DB::transaction(function () use ($actor, $post, $team, $time, $timezone, $mode, $targetId) {
            $post = Post::query()->where('team_id', $team->id)->lockForUpdate()->findOrFail($post->id);
            $all = $post->targets()->with('channel')->get();

            if ($all->contains(fn (PostTarget $target) => $target->status->isInFlight())) {
                throw new InvalidPostState('This post is being published right now. Try again in a moment.');
            }

            $targets = $all
                ->filter(fn (PostTarget $target) => in_array($target->status, [PostTargetStatus::Draft, PostTargetStatus::Scheduled], true))
                ->when($targetId !== null, fn (Collection $targets) => $targets->where('id', $targetId))
                ->values();

            if ($targets->isEmpty()) {
                throw new InvalidPostState($all->isEmpty() ? 'Pick at least one channel first.' : 'Nothing on this post can be scheduled.');
            }

            $post->setRelation('targets', $all);
            $report = $this->validator->validate($post, $targets);

            if (! $report->valid()) {
                throw new PostValidationFailed($report);
            }

            $earliest = $post->scheduled_at === null ? null : CarbonImmutable::instance($post->scheduled_at);

            // Queue mode: one free slot per channel, claimed under a lock on the channel.
            $slots = $mode === self::MODE_QUEUE ? $this->slots->claim($team, $targets, $time) : [];

            foreach ($targets as $target) {
                $slot = $slots[$target->id] ?? null;

                $this->schedule($team, $target, $slot ?? $this->timeFor($target, $time, $earliest, $mode, $targetId !== null), $targetId !== null && $slot === null, $slot);
            }

            $post->forceFill(['schedule_mode' => $mode, 'timezone' => $timezone])->save();
            $post = $this->settle->handle($post) ?? $post;

            Audit::record('post.scheduled', $post, [
                'mode' => $mode,
                'scheduled_at' => $post->scheduled_at?->toIso8601String(),
                'timezone' => $timezone,
                'targets' => $targets->count(),
            ], $team, actor: $actor);

            DB::afterCommit(fn () => event(new PostScheduled($post->id, $post->team_id)));

            return $post;
        });

        // "Publish now" should not wait for the dispatcher's next minute.
        if ($mode === self::MODE_NOW) {
            $this->dispatch->handle($post->id);
        }

        return $post->refresh();
    }

    /**
     * When one target goes out. A channel's own time is kept when the post
     * is scheduled, and moves by the same distance when the post is moved.
     */
    private function timeFor(PostTarget $target, CarbonImmutable $time, ?CarbonImmutable $postTime, string $mode, bool $single): CarbonImmutable
    {
        if ($mode === self::MODE_NOW || $single || ! $target->has_time_override || $target->scheduled_at === null) {
            return $time;
        }

        $own = CarbonImmutable::instance($target->scheduled_at);

        if ($target->status === PostTargetStatus::Scheduled && $postTime !== null) {
            $own = $own->addSeconds((int) $postTime->diffInSeconds($time, false));
        }

        if ($own->isBefore(CarbonImmutable::now()->subMinute())) {
            throw ValidationException::withMessages(['at' => "The time set for {$target->channel->name} has already passed."]);
        }

        return $own;
    }

    private function schedule(Team $team, PostTarget $target, CarbonImmutable $time, bool $ownTime, ?CarbonImmutable $slot = null): void
    {
        $from = $target->status;

        $this->quota->reserve($team, $target, $time);

        // A scheduled target can be claimed at any moment: the update names the status it was read in.
        $updated = PostTarget::query()
            ->whereKey($target->id)
            ->where('status', $from->value)
            ->update([
                'status' => PostTargetStatus::Scheduled->value,
                'scheduled_at' => $time,
                // Any other time than its slot takes the target out of the queue and frees the slot.
                'slot_at' => $slot,
                'due_at' => $target->hold_reason?->waitsForChannel() ? null : $time,
                'hold_reason' => $target->hold_reason?->waitsForChannel() ? $target->hold_reason->value : null,
                'attempts' => 0,
                'has_time_override' => $ownTime ? true : $target->has_time_override,
                'usage_period' => $target->usage_period?->toDateString(),
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new InvalidPostState('This post is being published right now. Try again in a moment.');
        }

        $target->refresh();

        // A paused channel does not block scheduling: the post waits for it.
        $reason = $target->hold_reason === null ? $this->holds->reasonFor($target->channel) : null;

        if ($reason === HoldReason::ChannelPaused || $reason === HoldReason::ChannelOverPlan) {
            $this->holds->hold($target, $reason, from: PostTargetStatus::Scheduled);
        }
    }
}
