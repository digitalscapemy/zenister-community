/** The five metrics every platform is mapped onto. `null` = the platform does not report it. */
export type MetricKey =
    | 'impressions'
    | 'reach'
    | 'engagement'
    | 'clicks'
    | 'followers';

export type MetricValues = Record<MetricKey, number | null>;

export type InsightsView = 'overview' | 'channels' | 'posts' | 'best_time';

export type RangePreset =
    | '7d'
    | '30d'
    | '90d'
    | 'this_month'
    | 'last_month'
    | 'custom';

/** The days a report covers, in the workspace's timezone (`YYYY-MM-DD`). */
export type InsightsRange = {
    preset: RangePreset;
    from: string;
    to: string;
    days: number;
    previous_from: string;
    previous_to: string;
    timezone: string;
};

/**
 * `ready`: numbers are being read. `pending`: connected, first sync not done.
 * `missing_scope` and `reconnect`: the person has to reconnect the channel.
 * `failed` and `waiting`: the last sync did not finish; older numbers still show.
 * `unsupported`, `disabled`, `disconnected`: nothing new will be read.
 */
export type InsightsChannelStatus =
    | 'ready'
    | 'pending'
    | 'missing_scope'
    | 'reconnect'
    | 'failed'
    | 'waiting'
    | 'unsupported'
    | 'disabled'
    | 'disconnected';

export type InsightsChannel = {
    id: string;
    name: string;
    handle: string | null;
    platform: string;
    avatar_url: string | null;
    connected: boolean;
    status: InsightsChannelStatus;
    message: string | null;
    synced_at: string | null;
    /** Metrics this platform reports at all. */
    reported: MetricKey[];
    /** Metric => what it means on this platform, or why it is missing. */
    notes: Partial<Record<MetricKey, string>>;
    /** Days of history the platform keeps. 0 = none: its numbers start with the first sync. */
    history_days: number;
    /** The first day this channel has numbers for (`YYYY-MM-DD`). */
    first_day: string | null;
};

export type InsightsDay = MetricValues & {
    date: string;
    /** Posts published that day. */
    posts: number;
};

export type InsightsSummary = {
    totals: MetricValues;
    previous: MetricValues;
    follower_change: number | null;
    posts_published: number;
    previous_posts_published: number;
    /** false = the period before is no longer stored in full, so nothing is compared. */
    comparable: boolean;
    daily: InsightsDay[];
    synced_at: string | null;
};

export type InsightsChannelRow = {
    channel_id: string;
    totals: MetricValues;
    previous: MetricValues;
    follower_change: number | null;
    posts: number;
    /** Engagement divided by impressions, 0 to 1. */
    engagement_rate: number | null;
};

export type PostSort =
    | 'published_at'
    | 'impressions'
    | 'reach'
    | 'engagement'
    | 'clicks';

export type InsightsPost = {
    id: string;
    post_id: string;
    channel_id: string;
    platform: string;
    text: string;
    permalink: string | null;
    published_at: string | null;
    synced_at: string | null;
    metrics: {
        impressions: number | null;
        reach: number | null;
        engagement: number | null;
        clicks: number | null;
        video_views: number | null;
    };
    breakdown: Record<string, number>;
};

export type InsightsPosts = {
    data: InsightsPost[];
    total: number;
    /** More posts were published in the range than one report reads. */
    truncated: boolean;
};

export type InsightsPostDay = {
    date: string;
    impressions: number | null;
    reach: number | null;
    engagement: number | null;
    clicks: number | null;
    video_views: number | null;
};

/** One post for the detail drawer: `daily` holds its totals as they stood each day. */
export type InsightsPostDetail = InsightsPost & { daily: InsightsPostDay[] };

export type PostMetricKey = keyof InsightsPost['metrics'];

export type FollowerSeries = {
    channel_id: string;
    /** The first and the last day of the range that were read. */
    first: number;
    last: number;
    change: number;
    points: { date: string; followers: number | null }[];
};

/** A weekday (1 = Monday to 7 = Sunday) and hour (0 to 23) in the workspace's timezone. */
export type BestTimeCell = {
    weekday: number;
    hour: number;
    posts: number;
    /** Average engagement of the posts published then. */
    engagement: number;
    /** Against the usual post of the same channel: 1.4 = 40% more. */
    score: number;
};

export type BestTime = {
    window: { from: string; to: string; days: number };
    /** Published posts in the window, and how many of them have an engagement number. */
    posts: number;
    measured: number;
    minimum: { posts: number; cell_posts: number };
    /** false = too few posts to say anything: `cells` and `top` are empty. */
    enough: boolean;
    reason: 'no_posts' | 'no_numbers' | 'too_few' | 'no_engagement' | null;
    /** Average engagement of a post in the window. */
    typical: number | null;
    /** `enough` = has the posts it takes to be called a best time. */
    cells: (BestTimeCell & { enough: boolean })[];
    /** Best first; may be empty when no hour stands out. */
    top: BestTimeCell[];
    truncated: boolean;
};

/** How far back the workspace's plan shows. `null` = no limit. */
export type InsightsHistory = {
    days: number | null;
    earliest: string | null;
};

export type InsightsFilters = {
    channel: string | null;
    sort: PostSort;
    q: string;
};

export type InsightsPageProps = {
    view: InsightsView;
    range: InsightsRange;
    max_range_days: number;
    /** Seconds between two "Refresh now" for one channel. */
    refresh_cooldown: number;
    /** Insights are not part of the workspace's plan: nothing else is sent. */
    locked: boolean;
    history?: InsightsHistory;
    /** The range starts before the plan's history: nothing was read. */
    refused?: { message: string } | null;
    filters?: InsightsFilters;
    channels?: InsightsChannel[];
    connected_channels?: number;
    summary?: InsightsSummary;
    channel_rows?: InsightsChannelRow[];
    posts?: InsightsPosts;
    top_posts?: InsightsPost[];
    /** Only on the Channels view with all channels. */
    follower_series?: FollowerSeries[];
    /** Only on the Best time view. */
    best_time?: BestTime | null;
};
