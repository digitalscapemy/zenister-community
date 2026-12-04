<?php

namespace App\Entitlements;

use App\Actions\Engine\TargetHolds;
use App\Audit\Audit;
use App\Entitlements\Events\PlanLimitsApplied;
use App\Enums\ChannelStatus;
use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Exceptions\PlanLimitReached;
use App\Flows\FlowStatus;
use App\Models\Channel;
use App\Models\Flow;
use App\Models\PostTarget;
use App\Models\Team;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What happens to the things a workspace has MORE of than its plan allows,
 * after a plan ended or was downgraded (or an admin lowered a limit).
 * Nothing is ever deleted and nothing is failed. One rule each:
 *
 *   Channels   The channels connected first stay; the newest ones over the
 *              limit are PAUSED (status `paused`, reason `plan_limit`), and
 *              the posts scheduled for them are held. The owner chooses
 *              which to keep on the Channels screen: pause or disconnect
 *              one that is kept, then resume one that was paused. Resuming
 *              is refused while every place is taken. When the plan has
 *              room again, channels paused for the plan resume by
 *              themselves, oldest first. A channel someone paused by hand
 *              stays paused.
 *   Flows      The flows created first stay on; the newest ones over the
 *              limit are SWITCHED OFF, with the reason on the flow. They
 *              are not switched on again automatically: an automation that
 *              starts by itself is a surprise. A member switches on the
 *              ones they want while there is room.
 *   Members    Everyone KEEPS their access. Nobody new can be invited and
 *              no open invitation can be accepted until the workspace is
 *              within its limit again (already enforced where invitations
 *              are made and accepted; nothing to do here).
 *   Posts      "Posts per month" counts one per channel a post goes to, in
 *              the month it is scheduled in. In each month, what already
 *              went out comes first, then scheduled posts in the order of
 *              their time. Scheduled posts beyond the allowance are HELD
 *              (`plan_post_limit`); they keep their time and their place,
 *              and are released when the plan has room (an upgrade, or an
 *              earlier post of that month returned to draft). A held post
 *              whose time has passed goes out as soon as it is released.
 *
 * `apply()` brings one workspace in line and is safe to run at any time,
 * any number of times. It runs whenever a subscription changes plan
 * (App\Billing\Subscriptions, AssignPlan), and for every workspace about
 * once an hour from `billing:run`, which catches what has no event of its
 * own: an admin's override that ran out, a plan whose numbers were edited.
 * The publish job asks `exceedsAllowance()` at the last moment as well, so
 * a post over the allowance never goes out in between.
 */
class PlanEnforcement
{
    /** `channels.status_reason` of a channel that was paused because the plan has no room for it. */
    public const CHANNEL_PAUSE_REASON = 'plan_limit';

    /** `flows.paused_reason` of a flow that was switched off because the plan has no room for it. */
    public const FLOW_PAUSE_REASON = 'Switched off because this workspace has more active flows than its plan includes. Switch it on again once there is room.';

    public function __construct(private Entitlements $entitlements, private TargetHolds $holds) {}

    /**
     * Bring a workspace in line with its plan.
     */
    public function apply(Team $team): PlanEnforcementResult
    {
        $this->entitlements->forget($team);
        $plan = $this->entitlements->for($team);
        $result = new PlanEnforcementResult;

        $this->channels($team, $plan, $result);
        $this->flows($team, $plan, $result);
        $this->posts($team, $plan, $result);

        $this->entitlements->forget($team);

        if ($result->changed()) {
            Audit::system('plan.limits_applied', $team, $result->toArray(), $team, $team->name);

            DB::afterCommit(fn () => event(new PlanLimitsApplied($team->id, $result)));
        }

        return $result;
    }

    /**
     * Every workspace, one after the other. The safety net behind the
     * events; see the class comment.
     *
     * @return int How many workspaces had something changed.
     */
    public function sweep(): int
    {
        $changed = 0;

        Team::query()->eachById(function (Team $team) use (&$changed) {
            if ($this->apply($team)->changed()) {
                $changed++;
            }
        }, 200);

        return $changed;
    }

    /**
     * Look again at the workspaces that have posts waiting for their plan:
     * a place may have opened (an earlier post went back to draft). Run
     * every minute with the dispatcher.
     *
     * @return int How many posts were released.
     */
    public function sweepPostHolds(): int
    {
        $released = 0;

        $teams = PostTarget::query()->held()->where('hold_reason', HoldReason::PlanPostLimit->value)->distinct()->pluck('team_id');

        foreach (Team::query()->whereIn('id', $teams)->get() as $team) {
            $this->entitlements->forget($team);
            $result = new PlanEnforcementResult;

            $this->posts($team, $this->entitlements->for($team), $result);

            $released += $result->postsReleased;
        }

        return $released;
    }

    /**
     * Whether a paused channel may be resumed: the plan must have a place
     * that no other channel takes. Every connected channel that is not
     * paused takes one, whatever its health.
     */
    public function canResume(Channel $channel): bool
    {
        $limit = $this->ceiling($this->entitlements->for($channel->team), Limit::Channels);

        return $limit === null || $this->openChannels($channel->team_id) < $limit;
    }

    /**
     * @throws PlanLimitReached when every place of the plan is taken by another channel.
     */
    public function ensureCanResume(Channel $channel): void
    {
        if ($this->canResume($channel)) {
            return;
        }

        throw (new PlanLimitReached(
            Limit::Channels,
            $this->openChannels($channel->team_id),
            (int) $this->entitlements->for($channel->team)->limit(Limit::Channels),
        ))->forTeam($channel->team);
    }

    /**
     * How many connected channels are not paused.
     */
    public function openChannels(int $teamId): int
    {
        return Channel::query()
            ->where('team_id', $teamId)
            ->connected()
            ->where('status', '!=', ChannelStatus::Paused->value)
            ->count();
    }

    /**
     * Whether a target is beyond what the plan allows in its month: asked
     * by the publish job right before it starts. Posts made with a test
     * API key reserve nothing and are never beyond.
     */
    public function exceedsAllowance(PostTarget $target): bool
    {
        if ($target->usage_period === null) {
            return false;
        }

        $limit = $this->ceiling($this->entitlements->for($target->post->team), Limit::PostsMonthly);

        if ($limit === null) {
            return false;
        }

        $date = $target->usage_period->toDateString();
        $month = fn (): Builder => $this->month($target->team_id, $date);

        if ($month()->count() <= $limit) {
            return false;
        }

        $ahead = $target->scheduled_at === null ? 0 : $month()
            ->whereIn('status', self::waiting())
            ->where(fn (Builder $earlier) => $earlier
                ->where('scheduled_at', '<', $target->scheduled_at)
                ->orWhere(fn (Builder $same) => $same->where('scheduled_at', $target->scheduled_at)->where('id', '<', $target->id)))
            ->count();

        return $month()->whereNotIn('status', self::waiting())->count() + $ahead >= $limit;
    }

    /**
     * Where a workspace stands against its plan, for the screens that
     * explain it (Plan and billing).
     *
     * @return array{
     *     channels: array{allowed: int|null, paused: int},
     *     flows: array{allowed: int|null, switched_off: int},
     *     members: array{allowed: int|null, used: int, over: int},
     *     posts: array{allowed: int|null, held: int},
     * }
     */
    public function standing(Team $team): array
    {
        $plan = $this->entitlements->for($team);
        $members = $plan->limit(Limit::Members);
        $membersUsed = $plan->used(Limit::Members);

        return [
            'channels' => [
                'allowed' => $plan->limit(Limit::Channels),
                'paused' => Channel::query()
                    ->where('team_id', $team->id)
                    ->connected()
                    ->where('status', ChannelStatus::Paused->value)
                    ->where('status_reason', self::CHANNEL_PAUSE_REASON)
                    ->count(),
            ],
            'flows' => [
                'allowed' => $plan->limit(Limit::ActiveFlows),
                'switched_off' => Flow::query()
                    ->where('team_id', $team->id)
                    ->where('status', FlowStatus::Paused->value)
                    ->where('paused_reason', self::FLOW_PAUSE_REASON)
                    ->count(),
            ],
            'members' => [
                'allowed' => $members,
                'used' => $membersUsed,
                'over' => $members === null ? 0 : max(0, $membersUsed - $members),
            ],
            'posts' => [
                'allowed' => $plan->limit(Limit::PostsMonthly),
                'held' => PostTarget::query()
                    ->where('team_id', $team->id)
                    ->held()
                    ->where('hold_reason', HoldReason::PlanPostLimit->value)
                    ->count(),
            ],
        ];
    }

    /**
     * Pause the newest channels over the limit; resume the ones paused for
     * the plan while there is room.
     */
    private function channels(Team $team, TeamEntitlements $plan, PlanEnforcementResult $result): void
    {
        $limit = $this->ceiling($plan, Limit::Channels);

        $connected = Channel::query()
            ->where('team_id', $team->id)
            ->connected()
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $open = $connected->filter(fn (Channel $channel) => $channel->status !== ChannelStatus::Paused)->values();

        if ($limit !== null && $open->count() > $limit) {
            foreach ($open->slice($limit) as $channel) {
                // Saved as a model: ChannelObserver holds what is scheduled for it.
                $channel->forceFill(['status' => ChannelStatus::Paused, 'status_reason' => self::CHANNEL_PAUSE_REASON])->save();

                Audit::system('channel.paused', $channel, ['platform' => $channel->platform, 'reason' => self::CHANNEL_PAUSE_REASON], $team, $channel->name);

                $result->channelsPaused[] = $channel->id;
            }

            return;
        }

        $room = $limit === null ? PHP_INT_MAX : $limit - $open->count();

        $waiting = $connected
            ->filter(fn (Channel $channel) => $channel->status === ChannelStatus::Paused && $channel->status_reason === self::CHANNEL_PAUSE_REASON)
            ->take(max(0, $room));

        foreach ($waiting as $channel) {
            // Saved as a model: ChannelObserver releases what was waiting for it.
            $channel->forceFill(['status' => ChannelStatus::Active, 'status_reason' => null])->save();

            Audit::system('channel.resumed', $channel, ['platform' => $channel->platform, 'reason' => self::CHANNEL_PAUSE_REASON], $team, $channel->name);

            $result->channelsResumed[] = $channel->id;
        }
    }

    /**
     * Switch off the newest active flows over the limit.
     */
    private function flows(Team $team, TeamEntitlements $plan, PlanEnforcementResult $result): void
    {
        $limit = $this->ceiling($plan, Limit::ActiveFlows);

        if ($limit === null) {
            return;
        }

        $surplus = Flow::query()
            ->where('team_id', $team->id)
            ->where('status', FlowStatus::Active->value)
            ->orderBy('created_at')
            ->orderBy('id')
            // SQLite needs a LIMIT with an OFFSET.
            ->skip($limit)
            ->take(PHP_INT_MAX)
            ->get();

        foreach ($surplus as $flow) {
            $flow->forceFill(['status' => FlowStatus::Paused, 'paused_reason' => self::FLOW_PAUSE_REASON])->save();

            Audit::system('flow.disabled', $flow, ['was' => FlowStatus::Active->value, 'reason' => 'plan_limit'], $team, $flow->name);

            $result->flowsSwitchedOff[] = $flow->id;
        }
    }

    /**
     * Month by month: hold the scheduled posts beyond the allowance, and
     * release the ones that were held and now fit.
     */
    private function posts(Team $team, TeamEntitlements $plan, PlanEnforcementResult $result): void
    {
        $limit = $this->ceiling($plan, Limit::PostsMonthly);

        $months = PostTarget::query()
            ->where('team_id', $team->id)
            ->where('status', PostTargetStatus::Scheduled->value)
            ->whereNotNull('usage_period')
            ->distinct()
            ->toBase()
            ->pluck('usage_period')
            ->map(fn ($date) => substr((string) $date, 0, 10))
            ->unique();

        foreach ($months as $date) {
            $gone = $this->month($team->id, $date)->whereNotIn('status', self::waiting())->count();

            $waiting = $this->month($team->id, $date)
                ->whereIn('status', self::waiting())
                ->with(['channel.team', 'post.author', 'post.team'])
                ->orderBy('scheduled_at')
                ->orderBy('id')
                ->get();

            foreach ($waiting->values() as $place => $target) {
                $fits = $limit === null || $gone + $place < $limit;

                if ($fits && $target->hold_reason === HoldReason::PlanPostLimit) {
                    $result->postsReleased += (int) $this->holds->releaseFromPlan($target);
                } elseif (! $fits && $target->status === PostTargetStatus::Scheduled && $target->hold_reason === null) {
                    $result->postsHeld += (int) $this->holds->hold($target, HoldReason::PlanPostLimit, from: PostTargetStatus::Scheduled);
                }
            }
        }
    }

    /**
     * The limit to hold a workspace to, or null when there is none. A limit
     * that nobody defines (no plan, no default plan, no override: an
     * installation that is not set up) stops new things from being added,
     * as everywhere, but nothing that already exists is paused for it.
     */
    private function ceiling(TeamEntitlements $plan, Limit $limit): ?int
    {
        return $plan->defines($limit) ? $plan->limit($limit) : null;
    }

    /**
     * Every target of a workspace that counts in one quota month.
     *
     * @return Builder<PostTarget>
     */
    private function month(int $teamId, string $date): Builder
    {
        return PostTarget::query()
            ->where('team_id', $teamId)
            ->whereDate('usage_period', $date)
            ->where('status', '!=', PostTargetStatus::Draft->value);
    }

    /**
     * Statuses of a target that has not started going out: it can still be held.
     *
     * @return list<string>
     */
    private static function waiting(): array
    {
        return [PostTargetStatus::Scheduled->value, PostTargetStatus::Queued->value];
    }
}
