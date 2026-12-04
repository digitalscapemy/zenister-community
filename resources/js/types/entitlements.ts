/** Numeric plan limits, by the name used in API responses. */
export type EntitlementLimitKey =
    | 'channels'
    | 'members'
    | 'posts_per_month'
    | 'media_storage_bytes'
    | 'active_flows'
    | 'api_calls_per_month';

/** On/off plan features. */
export type EntitlementFeatureKey = 'inbox' | 'insights' | 'api' | 'mcp';

export type SubscriptionStatus =
    | 'trialing'
    | 'active'
    | 'past_due'
    | 'canceled'
    | 'expired';

export type EntitlementLimit = {
    used: number;
    /** `null` means unlimited. */
    allowed: number | null;
    /** `null` means unlimited. */
    remaining: number | null;
};

export type EntitlementsPlan = {
    key: string;
    name: string;
    /** `null` when the team has no subscription and falls back to the default plan. */
    status: SubscriptionStatus | null;
    trial_ends_at: string | null;
    current_period_ends_at: string | null;
};

/** Read-only overview of what the current team's plan allows and has used. */
export type EntitlementsSummary = {
    plan: EntitlementsPlan | null;
    /** The calendar month the monthly meters cover, as `YYYY-MM-DD` dates. */
    period: { from: string; to: string };
    limits: Record<EntitlementLimitKey, EntitlementLimit>;
    features: Record<EntitlementFeatureKey, boolean>;
};
