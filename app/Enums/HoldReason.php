<?php

namespace App\Enums;

/**
 * Why a scheduled target is waiting instead of going out. Stored in
 * `post_targets.hold_reason`. A held target is never failed: it goes out by
 * itself once the reason is gone.
 *
 * Three kinds:
 *   - waits for the channel (`waitsForChannel()`): no time is known, the
 *     target is released when the channel can be published to again;
 *   - waits for the plan (`waitsForPlan()`): no time is known either, the
 *     target is released when the workspace's plan has room for it;
 *   - waits for a time: `due_at` says when the engine looks again.
 */
enum HoldReason: string
{
    /** The channel must be reconnected by a person. */
    case ChannelReconnectRequired = 'channel_reconnect_required';
    /** Someone paused the channel. */
    case ChannelPaused = 'channel_paused';
    /** The workspace has more channels than its plan allows, and this one was paused for it. */
    case ChannelOverPlan = 'channel_over_plan';
    /** Publishing to the platform is switched off, or not built yet. */
    case ConnectorDisabled = 'connector_disabled';
    /** The workspace's plan does not offer the platform (any more). Someone has to change the plan. */
    case ConnectorNotInPlan = 'connector_not_in_plan';
    /** The post is beyond what the workspace's plan allows in its month. */
    case PlanPostLimit = 'plan_post_limit';
    /** Zenister's own developer app or bot was refused. A superadmin has to fix it. */
    case AppCredentials = 'app_credentials';
    /** The platform asked us to slow down for this channel. */
    case RateLimited = 'rate_limited';
    /** Another post is going out on the channel right now, or one just did: this one follows. */
    case ChannelBusy = 'channel_busy';
    /** The channel has published as many posts as we send a platform in an hour or a day. */
    case ChannelCapReached = 'channel_cap_reached';

    /**
     * Held until something happens to the channel (no time is known), as opposed to until `due_at`.
     */
    public function waitsForChannel(): bool
    {
        return in_array($this, [self::ChannelReconnectRequired, self::ChannelPaused, self::ChannelOverPlan, self::ConnectorDisabled, self::ConnectorNotInPlan], true);
    }

    /**
     * Held until the workspace's plan has room (no time is known).
     */
    public function waitsForPlan(): bool
    {
        return $this === self::PlanPostLimit;
    }

    /**
     * Whether `due_at` says when the engine looks again.
     */
    public function waitsForTime(): bool
    {
        return ! $this->waitsForChannel() && ! $this->waitsForPlan();
    }

    /**
     * A wait of seconds that is the engine's own business: nobody is told
     * (no event, no webhook), it only shows on the post while it lasts.
     */
    public function isBrief(): bool
    {
        return $this === self::ChannelBusy;
    }

    /**
     * One sentence for the person, naming the channel or platform.
     */
    public function message(string $channel, string $platform): string
    {
        return match ($this) {
            self::ChannelReconnectRequired => "{$channel} needs to be reconnected before we can post to it. This post will go out once it is.",
            self::ChannelPaused => "{$channel} is paused. This post will go out when the channel is resumed.",
            self::ChannelOverPlan => "{$channel} is paused because this workspace has more channels than its plan includes. This post will go out when the channel is resumed or the plan is upgraded.",
            self::ConnectorDisabled => "Publishing to {$platform} is not available right now. This post will go out when it is.",
            self::ConnectorNotInPlan => "{$platform} is not part of this workspace's plan. This post will go out once the plan includes it.",
            self::PlanPostLimit => "This post is beyond the posts this workspace's plan includes for its month. It will go out once the plan has room for it.",
            self::AppCredentials => "Zenister's connection to {$platform} needs attention from our side. This post will go out once it is fixed.",
            self::RateLimited => "{$platform} asked us to slow down. This post will go out shortly.",
            self::ChannelBusy => "Another post is going out on {$channel}. This one follows in a moment.",
            self::ChannelCapReached => "{$channel} has reached the number of posts we send to {$platform} in an hour or a day. This post will go out as soon as there is room.",
        };
    }
}
