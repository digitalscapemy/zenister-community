<?php

namespace App\Entitlements;

/**
 * Numeric plan limits. The value is the key stored in `plans.entitlements`
 * and `teams.limit_overrides`; a stored null means unlimited.
 *
 * Source of the list: the product spec section 9.
 */
enum Limit: string
{
    case Channels = 'channels.max';
    case Members = 'members.max';
    case PostsMonthly = 'posts.monthly';
    case MediaStorage = 'media.storage_gb';
    case ActiveFlows = 'flows.active';
    case ApiCallsMonthly = 'api.calls_monthly';
    // How many workspaces the owner of this workspace may own in all. The
    // best plan among the workspaces they own decides (User::canCreateWorkspaces).
    case Workspaces = 'workspaces.max';
    // How many days back Insights shows (today included). Nothing is
    // "used": see App\Insights\InsightsHistory.
    case InsightsHistoryDays = 'insights.history_days';

    /**
     * The name used in API responses, error payloads and Inertia props.
     */
    public function apiName(): string
    {
        return match ($this) {
            self::Channels => 'channels',
            self::Members => 'members',
            self::PostsMonthly => 'posts_per_month',
            self::MediaStorage => 'media_storage_bytes',
            self::ActiveFlows => 'active_flows',
            self::ApiCallsMonthly => 'api_calls_per_month',
            self::Workspaces => 'workspaces',
            self::InsightsHistoryDays => 'insights_history_days',
        };
    }

    /**
     * Human readable name, used in messages shown to people.
     */
    public function label(): string
    {
        return match ($this) {
            self::Channels => 'channels',
            self::Members => 'team members',
            self::PostsMonthly => 'posts per month',
            self::MediaStorage => 'media storage',
            self::ActiveFlows => 'active flows',
            self::ApiCallsMonthly => 'API calls per month',
            self::Workspaces => 'workspaces',
            self::InsightsHistoryDays => 'days of insights history',
        };
    }

    /**
     * Whether usage is counted over a calendar month in `usage_counters`
     * rather than read from what exists right now.
     */
    public function isMetered(): bool
    {
        return in_array($this, [self::PostsMonthly, self::ApiCallsMonthly], true);
    }

    /**
     * Whether something is counted against this limit. False for a limit
     * that only says how much may be seen (days of insights history):
     * there is no "used" to show next to it.
     */
    public function tracksUsage(): bool
    {
        return $this !== self::InsightsHistoryDays;
    }

    /**
     * Multiplier from the stored unit to the unit usage is measured in.
     * Storage is stored in GB and measured in bytes.
     */
    public function unitMultiplier(): int
    {
        return $this === self::MediaStorage ? 1024 ** 3 : 1;
    }
}
