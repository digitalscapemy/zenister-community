<?php

namespace App\Actions\Engine;

use App\Connectors\Runtime\ConnectorRegistry;
use App\Entitlements\PlanEnforcement;
use App\Enums\ChannelStatus;
use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Enums\PublishErrorClass;
use App\Events\Posts\PostTargetHeld;
use App\Models\Channel;
use App\Models\PostTarget;
use App\Notifications\Posts\PostHeldNotification;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Holding and releasing targets (owner decision 6): a channel that needs a
 * reconnect, is paused (by a person, or because the plan has no room for
 * it), whose platform is switched off, or whose platform the workspace's
 * plan does not offer HOLDS its scheduled posts. They stay `scheduled` with
 * a `hold_reason` and no `due_at`, and go out by themselves once the reason
 * is gone.
 *
 * Other reasons wait for a time (`due_at`): a platform's rate limit, the
 * channel being busy with another post, a cap per hour or day; or for the
 * plan to have room (App\Entitlements\PlanEnforcement). See HoldReason.
 *
 * Called when a channel's status changes (ChannelObserver), by the
 * dispatcher every minute as a safety net (`sweep()`), and by the publish
 * job when it finds the reason at the last moment.
 */
class TargetHolds
{
    public function __construct(private ConnectorRegistry $registry) {}

    /**
     * The reason a channel cannot be published to right now, or null.
     */
    public function reasonFor(Channel $channel): ?HoldReason
    {
        return match (true) {
            $channel->status === ChannelStatus::ReconnectRequired => HoldReason::ChannelReconnectRequired,
            // Paused because the plan has no room for it (PlanEnforcement), or by a person.
            $channel->status === ChannelStatus::Paused && $channel->status_reason === PlanEnforcement::CHANNEL_PAUSE_REASON => HoldReason::ChannelOverPlan,
            $channel->status === ChannelStatus::Paused => HoldReason::ChannelPaused,
            ! $this->registry->has($channel->platform), $this->registry->publisher($channel->platform) === null => HoldReason::ConnectorDisabled,
            // Checked when connecting, and again here: a plan can change after a channel was connected.
            ! $this->registry->inPlan($channel->team, $channel->platform) => HoldReason::ConnectorNotInPlan,
            default => null,
        };
    }

    /**
     * The channel just stopped being publishable: hold what is scheduled
     * for it, and tell each author once when a reconnect is needed.
     *
     * @return int How many targets were put on hold.
     */
    public function holdForChannel(Channel $channel): int
    {
        $reason = $this->reasonFor($channel);

        if ($reason === null) {
            return 0;
        }

        $held = 0;

        PostTarget::query()
            ->where('channel_id', $channel->id)
            ->where('status', PostTargetStatus::Scheduled->value)
            ->whereNull('hold_reason')
            ->with(['post.author', 'post.team', 'channel'])
            ->orderBy('scheduled_at')
            ->get()
            ->each(function (PostTarget $target) use ($reason, &$held) {
                if ($this->hold($target, $reason, from: PostTargetStatus::Scheduled)) {
                    $held++;
                }
            });

        return $held;
    }

    /**
     * Put one target on hold. Guarded: nothing happens when the target has
     * moved on (another worker, another lease) since it was read.
     *
     * @param  CarbonImmutable|null  $until  When to look again, for a reason that waits for a time. Reasons
     *                                       that wait for the channel or the plan have no time (`due_at` null).
     * @param  string|null  $leaseToken  The caller's lease, when it holds one.
     */
    public function hold(PostTarget $target, HoldReason $reason, ?CarbonImmutable $until = null, PostTargetStatus $from = PostTargetStatus::Queued, ?string $leaseToken = null, ?string $message = null): bool
    {
        if (! $from->canTransitionTo(PostTargetStatus::Scheduled)) {
            return false;
        }

        $channel = $target->channel;
        $reconnect = $reason === HoldReason::ChannelReconnectRequired;

        $updated = PostTarget::query()
            ->whereKey($target->id)
            ->where('status', $from->value)
            ->when($leaseToken !== null, fn (Builder $query) => $query->where('lease_token', $leaseToken))
            ->when($from === PostTargetStatus::Scheduled, fn (Builder $query) => $query->whereNull('hold_reason'))
            ->update([
                'status' => PostTargetStatus::Scheduled->value,
                'hold_reason' => $reason->value,
                'held_at' => now(),
                'due_at' => $reason->waitsForTime() ? ($until ?? now()) : null,
                'lease_token' => null,
                'lease_expires_at' => null,
                'error_class' => $reconnect ? PublishErrorClass::ReconnectRequired->value : null,
                'error_code' => $reconnect ? ($channel->status_reason ?? 'token_expired') : null,
                'error_message' => $reconnect ? ($message ?? "{$channel->name} needs to be reconnected before we can post to it.") : null,
                'error_detail' => null,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            return false;
        }

        $target->refresh();

        // A wait of seconds behind another post of the channel is nobody's news.
        if (! $reason->isBrief()) {
            DB::afterCommit(fn () => event(new PostTargetHeld($target->id, $target->post_id, $target->team_id)));
        }

        if ($reconnect) {
            $this->notify($target);
        }

        return true;
    }

    /**
     * The channel is publishable again (reconnected, resumed): let what was
     * waiting for it go. A time that has passed means now.
     *
     * @return int How many targets were released.
     */
    public function releaseForChannel(Channel $channel): int
    {
        if ($channel->disconnected_at !== null || $this->reasonFor($channel) !== null) {
            return 0;
        }

        return $this->release(PostTarget::query()->where('channel_id', $channel->id));
    }

    /**
     * The plan has room for a target that was held for it
     * (HoldReason::PlanPostLimit): let it go. A time that has passed means
     * now. When its channel cannot be published to either, it goes on
     * waiting for the channel instead.
     */
    public function releaseFromPlan(PostTarget $target): bool
    {
        $now = CarbonImmutable::now();

        $released = PostTarget::query()
            ->whereKey($target->id)
            ->where('status', PostTargetStatus::Scheduled->value)
            ->where('hold_reason', HoldReason::PlanPostLimit->value)
            ->update([
                'hold_reason' => null,
                'held_at' => null,
                'due_at' => $target->scheduled_at !== null && $target->scheduled_at->isAfter($now) ? $target->scheduled_at : $now,
                'updated_at' => $now,
            ]);

        if ($released !== 1) {
            return false;
        }

        $target->refresh();

        $reason = $this->reasonFor($target->channel);

        if ($reason !== null) {
            $this->hold($target, $reason, from: PostTargetStatus::Scheduled);
        }

        return true;
    }

    /**
     * Release every held target whose reason is gone, whichever way that
     * happened (a superadmin switched a platform back on, the workspace
     * moved to a plan that offers the platform, a missed event).
     */
    public function sweep(): int
    {
        $released = 0;

        Channel::query()
            ->whereIn('id', PostTarget::query()->held()->whereIn('hold_reason', $this->channelReasons())->select('channel_id'))
            ->get()
            ->each(function (Channel $channel) use (&$released) {
                $released += $this->releaseForChannel($channel);
            });

        return $released;
    }

    /**
     * @param  Builder<PostTarget>  $query
     */
    private function release(Builder $query): int
    {
        $now = CarbonImmutable::now();
        $released = 0;

        $query->held()->whereIn('hold_reason', $this->channelReasons())->get(['id', 'scheduled_at'])
            ->each(function (PostTarget $target) use ($now, &$released) {
                $released += PostTarget::query()
                    ->whereKey($target->id)
                    ->where('status', PostTargetStatus::Scheduled->value)
                    ->whereNotNull('hold_reason')
                    ->update([
                        'hold_reason' => null,
                        'held_at' => null,
                        'due_at' => $target->scheduled_at !== null && $target->scheduled_at->isAfter($now) ? $target->scheduled_at : $now,
                        'error_class' => null,
                        'error_code' => null,
                        'error_message' => null,
                        'error_detail' => null,
                        'notified_at' => null,
                        'updated_at' => $now,
                    ]);
            });

        return $released;
    }

    /**
     * Tell the author, once per channel and incident: not again for every
     * further post that is waiting for the same channel.
     */
    private function notify(PostTarget $target): void
    {
        $author = $target->post->author;

        if ($author === null) {
            return;
        }

        $already = PostTarget::query()
            ->where('channel_id', $target->channel_id)
            ->where('hold_reason', HoldReason::ChannelReconnectRequired->value)
            ->whereNotNull('notified_at')
            ->whereHas('post', fn (Builder $query) => $query->where('author_id', $author->id))
            ->exists();

        $target->forceFill(['notified_at' => now()])->save();

        if (! $already) {
            DB::afterCommit(fn () => $author->notify(new PostHeldNotification($target->post, $target)));
        }
    }

    /**
     * @return list<string>
     */
    private function channelReasons(): array
    {
        return array_values(array_map(
            fn (HoldReason $reason) => $reason->value,
            array_filter(HoldReason::cases(), fn (HoldReason $reason) => $reason->waitsForChannel()),
        ));
    }
}
