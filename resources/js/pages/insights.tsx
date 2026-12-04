import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    BarChart3,
    Check,
    ChevronDown,
    Clock,
    Download,
    Globe,
    LayoutList,
    LineChart,
    Search,
} from 'lucide-react';
import { motion } from 'motion/react';
import { useMemo, useState } from 'react';
import type { FormEvent } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { EmptyState } from '@/components/zen/empty-state';
import { PageTitle } from '@/components/zen/page-title';
import { RefreshButton } from '@/components/zen/refresh-button';
import { Panel } from '@/components/zen/panel';
import { PlatformIcon, platformName } from '@/components/zen/platform-icon';
import { Screen } from '@/components/zen/screen';
import { BestTimeView } from '@/features/insights/best-time';
import { ChannelBars } from '@/features/insights/channel-bars';
import { ChannelNotices } from '@/features/insights/channel-notices';
import { ChannelsTable } from '@/features/insights/channels-table';
import { FollowerGrowth } from '@/features/insights/follower-growth';
import {
    METRICS,
    dayLabel,
    exact,
    meaning,
    metricLabel,
    startsLate,
    syncedLabel,
} from '@/features/insights/format';
import { MetricStrip } from '@/features/insights/metric-strip';
import { PostDrawer } from '@/features/insights/post-drawer';
import { PostsTable } from '@/features/insights/posts-table';
import { RangePicker } from '@/features/insights/range-picker';
import { TrendChart } from '@/features/insights/trend-chart';
import type {
    InsightsChannel,
    InsightsPageProps,
    InsightsView,
    MetricKey,
    PostSort,
    RangePreset,
} from '@/features/insights/types';
import { errorMessage, request } from '@/features/posts/api';
import { ChannelAvatar } from '@/features/posts/post-bits';
import { timezoneLabel } from '@/features/posts/time';
import { useCan } from '@/hooks/use-can';
import { fadeUp, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { channels as channelsRoute, insights } from '@/routes';
import { show as billing } from '@/routes/billing';
import { csv, refresh } from '@/routes/insights';

const VIEWS: { value: InsightsView; label: string; icon: typeof LineChart }[] =
    [
        { value: 'overview', label: 'Overview', icon: LineChart },
        { value: 'channels', label: 'Channels', icon: BarChart3 },
        { value: 'posts', label: 'Posts', icon: LayoutList },
        { value: 'best_time', label: 'Best time', icon: Clock },
    ];

/** "Ada", "Ada and Bo", "Ada, Bo and 2 more". */
function names(channels: InsightsChannel[]): string {
    const list = channels.map((channel) => channel.name);

    if (list.length <= 2) {
        return list.join(' and ');
    }

    return `${list.slice(0, 2).join(', ')} and ${list.length - 2} more`;
}

type Query = {
    view: InsightsView;
    range: RangePreset;
    from: string | null;
    to: string | null;
    channel: string | null;
    sort: PostSort;
    q: string;
};

const pill =
    'inline-flex rounded-full bg-(--c) px-4 py-2 text-sm font-semibold text-[#111] transition-transform hover:scale-[1.03] active:scale-95';

export default function Insights({
    view,
    range,
    max_range_days: maxRangeDays,
    locked,
    history,
    refused = null,
    filters = { channel: null, sort: 'published_at', q: '' },
    channels = [],
    connected_channels: connectedChannels = 0,
    summary,
    channel_rows: channelRows = [],
    posts = { data: [], total: 0, truncated: false },
    top_posts: topPosts = [],
    follower_series: followerSeries = [],
    best_time: bestTime = null,
}: InsightsPageProps) {
    const { currentTeam } = usePage().props;
    const workspace = currentTeam?.slug ?? '';
    const can = useCan();
    const canExport = can('insights:export');

    const [loading, setLoading] = useState(false);
    const [refreshing, setRefreshing] = useState(false);
    const [search, setSearch] = useState(filters.q);
    const [openPost, setOpenPost] = useState<string | null>(null);

    const [metric, setMetric] = useState<MetricKey>(
        () =>
            METRICS.find(({ key }) => summary?.totals[key] !== null)?.key ??
            'impressions',
    );

    const channelMap = useMemo(
        () => new Map(channels.map((channel) => [channel.id, channel])),
        [channels],
    );
    const rowMap = useMemo(
        () => new Map(channelRows.map((row) => [row.channel_id, row])),
        [channelRows],
    );

    const chosen = filters.channel
        ? (channelMap.get(filters.channel) ?? null)
        : null;

    const current: Query = {
        view,
        range: range.preset,
        from: range.preset === 'custom' ? range.from : null,
        to: range.preset === 'custom' ? range.to : null,
        channel: filters.channel,
        sort: filters.sort,
        q: filters.q,
    };

    /** What goes in the address: only what differs from the defaults. */
    const queryOf = (next: Query): Record<string, string> => {
        const query: Record<string, string> = {};

        if (next.view !== 'overview') {
            query.view = next.view;
        }

        if (next.range === 'custom' && next.from && next.to) {
            query.range = 'custom';
            query.from = next.from;
            query.to = next.to;
        } else if (next.range !== '30d' && next.range !== 'custom') {
            query.range = next.range;
        }

        if (next.channel) {
            query.channel = next.channel;
        }

        if (next.view === 'posts' && next.sort !== 'published_at') {
            query.sort = next.sort;
        }

        if (next.view === 'posts' && next.q !== '') {
            query.q = next.q;
        }

        return query;
    };

    const go = (changes: Partial<Query>) => {
        if (!workspace) {
            return;
        }

        router.get(
            insights({ query: queryOf({ ...current, ...changes }) })
                .url,
            {},
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            },
        );
    };

    const refreshNow = () => {
        if (refreshing || !workspace) {
            return;
        }

        setRefreshing(true);

        request<{ queued: number; waiting: number }>(refresh(), {})
            .then(({ queued, waiting }) => {
                if (queued > 0) {
                    toast.success(
                        queued === 1
                            ? 'Refreshing 1 channel. New numbers show in a moment.'
                            : `Refreshing ${queued} channels. New numbers show in a moment.`,
                    );

                    // The sync runs on the queue: look again once it had time to finish.
                    window.setTimeout(() => router.reload(), 8000);
                } else if (waiting > 0) {
                    toast.message(
                        'These numbers were refreshed a moment ago. Try again in a few minutes.',
                    );
                } else {
                    toast.message('No channel can be refreshed right now.');
                }
            })
            .catch((error: unknown) => toast.error(errorMessage(error)))
            .finally(() => setRefreshing(false));
    };

    const submitSearch = (event: FormEvent) => {
        event.preventDefault();
        go({ q: search.trim() });
    };

    const now = new Date();
    const lastSync = channels.reduce<string | null>(
        (latest, channel) =>
            channel.synced_at && (!latest || channel.synced_at > latest)
                ? channel.synced_at
                : latest,
        null,
    );

    const reporting = channels.filter((channel) => channel.reported.length > 0);
    const hasNumbers =
        summary !== undefined &&
        (METRICS.some(({ key }) => summary.totals[key] !== null) ||
            summary.posts_published > 0 ||
            channelRows.length > 0);

    /** Why the selected channels show no number for a metric. */
    const missing = (key: MetricKey): string | null => {
        const scope = chosen ? [chosen] : reporting;

        if (
            scope.length === 0 ||
            scope.some((item) => item.reported.includes(key))
        ) {
            return null;
        }

        return scope.length === 1
            ? (scope[0].notes[key] ??
                  `${platformName(scope[0].platform)} does not report this`)
            : 'None of these channels report this';
    };

    /** Channels whose numbers count towards a metric on this screen. */
    const counted = (key: MetricKey) =>
        (chosen ? [chosen] : reporting).filter(
            (channel) =>
                channel.reported.includes(key) &&
                (rowMap.get(channel.id)?.totals[key] ?? null) !== null,
        );

    /** What a total really counts, where the platforms mean something else by it. */
    const meaningOf = (
        key: MetricKey,
    ): { note: string; detail?: string } | null => {
        const scope = counted(key);
        const noted = scope.filter((channel) => meaning(channel, key));

        if (noted.length === 0) {
            return null;
        }

        const kinds = new Map<string, Set<string>>();

        noted.forEach((channel) => {
            const note = meaning(channel, key) ?? '';

            kinds.set(
                note,
                (kinds.get(note) ?? new Set()).add(
                    platformName(channel.platform),
                ),
            );
        });

        const detail = [...kinds]
            .map(
                ([note, platforms]) =>
                    `${note} for ${[...platforms].join(', ')}`,
            )
            .join('; ');

        if (scope.length === 1) {
            return { note: [...kinds.keys()][0] };
        }

        if (kinds.size === 1) {
            const [note] = [...kinds.keys()];

            return noted.length === scope.length
                ? { note, detail }
                : { note: `Includes ${note.toLowerCase()}`, detail };
        }

        return { note: 'Counted differently per platform', detail };
    };

    /** Channels that have no numbers for the start of the given days, because their platform keeps none. */
    const late = (from: string, key?: MetricKey) =>
        (key ? counted(key) : chosen ? [chosen] : reporting).filter((channel) =>
            startsLate(channel, from),
        );

    /** Why a comparison with the period before is not like for like. */
    const caveat = (key: MetricKey): string | null => {
        if (key === 'followers') {
            return null;
        }

        const partial = late(range.previous_from, key);

        return partial.length === 0
            ? null
            : partial.length === 1 && partial[0].first_day
              ? `Not like for like: ${partial[0].name} has numbers only since ${dayLabel(partial[0].first_day)}`
              : `Not like for like: ${names(partial)} have numbers only since their first sync`;
    };

    const lateInRange = late(range.from);

    const exportUrl = (report: string) =>
        csv({
            query: { ...queryOf(current), report },
        }).url;

    const trend = (summary?.daily ?? []).map((day) => ({
        date: day.date,
        value: day[metric],
        posts: day.posts,
    }));

    const title = (
        <PageTitle lead="What is" accent="working?">
            {!locked && channels.length > 0 && (
                <>
                    <span
                        data-test="insights-synced"
                        className="font-mono text-xs text-muted-foreground"
                    >
                        {syncedLabel(lastSync, range.timezone, now)}
                    </span>
                    {canExport && (
                        <RefreshButton
                            onClick={refreshNow}
                            busy={refreshing}
                            label="Refresh now"
                            data-test="insights-refresh"
                        />
                    )}
                    {canExport &&
                        workspace &&
                        !refused &&
                        (view === 'channels' && !chosen ? (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        type="button"
                                        size="lg"
                                        variant="secondary"
                                        data-test="insights-export"
                                    >
                                        <Download className="size-5" />
                                        Export CSV
                                        <ChevronDown className="size-4 text-muted-foreground" />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    align="end"
                                    className="min-w-56"
                                >
                                    <DropdownMenuItem
                                        asChild
                                        className="min-h-10 rounded-lg text-[15px]"
                                    >
                                        <a
                                            href={exportUrl('channels')}
                                            download
                                        >
                                            Totals per channel
                                        </a>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        asChild
                                        className="min-h-10 rounded-lg text-[15px]"
                                    >
                                        <a
                                            href={exportUrl('followers')}
                                            download
                                        >
                                            Followers per day
                                        </a>
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        ) : (
                            <Button asChild size="lg" variant="secondary">
                                <a
                                    href={exportUrl(view)}
                                    download
                                    data-test="insights-export"
                                >
                                    <Download className="size-5" />
                                    Export CSV
                                </a>
                            </Button>
                        ))}
                </>
            )}
        </PageTitle>
    );

    if (locked) {
        return (
            <>
                <Head title="Insights" />
                <Screen section="insights">
                    {title}
                    <EmptyState title="Insights are not part of your plan">
                        Impressions, reach, engagement, clicks and followers for
                        every channel and post, side by side. Upgrade the
                        workspace's plan to switch them on.
                    </EmptyState>
                </Screen>
            </>
        );
    }

    if (channels.length === 0) {
        return (
            <>
                <Head title="Insights" />
                <Screen section="insights">
                    {title}
                    <EmptyState
                        title={
                            connectedChannels === 0
                                ? 'Connect a channel to see how it does'
                                : 'No numbers to show yet'
                        }
                        action={
                            workspace && (
                                <Link
                                    href={channelsRoute().url}
                                    className={pill}
                                >
                                    Go to Channels
                                </Link>
                            )
                        }
                    >
                        Once a channel is connected, its impressions, reach,
                        engagement, clicks and followers are read every day and
                        shown here, next to how each post performed.
                    </EmptyState>
                </Screen>
            </>
        );
    }

    const chart = summary && (
        <Panel className="grid grid-cols-[minmax(0,1fr)] gap-5 p-4 sm:p-6">
            <MetricStrip
                summary={summary}
                selected={metric}
                onSelect={setMetric}
                missing={missing}
                meaning={meaningOf}
                caveat={caveat}
            />
            <div className="grid grid-cols-[minmax(0,1fr)] gap-3">
                <div className="flex flex-wrap items-baseline justify-between gap-2 px-1">
                    <h2 className="font-display text-xl font-extrabold tracking-[-0.02em]">
                        {metricLabel(metric)} per day
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        {dayLabel(range.from)} – {dayLabel(range.to)} ·{' '}
                        {summary.posts_published === 1
                            ? '1 post published'
                            : `${exact(summary.posts_published)} posts published`}
                        <span className="hidden sm:inline">
                            {' '}
                            · compared with {dayLabel(
                                range.previous_from,
                            )} –{' '}
                            {dayLabel(range.previous_to)}
                        </span>
                    </p>
                </div>
                <TrendChart label={metricLabel(metric)} points={trend} />
                <p className="flex items-center gap-2 px-1 text-xs text-muted-foreground">
                    <span
                        aria-hidden
                        className="inline-block h-2.5 w-1 rounded-sm bg-white/30"
                    />
                    Bars under the line: posts published that day
                </p>
                {lateInRange.length > 0 && (
                    <p
                        data-test="insights-history-note"
                        className="px-1 text-xs text-warn"
                    >
                        {lateInRange.length === 1 && lateInRange[0].first_day
                            ? `${lateInRange[0].name}: numbers start on ${dayLabel(lateInRange[0].first_day)}, the first sync. ${platformName(lateInRange[0].platform)} keeps no history, so the days before are empty, not zero.`
                            : `${names(lateInRange)}: numbers start with each channel's first sync. These platforms keep no history, so the days before are empty, not zero.`}
                    </p>
                )}
                {!summary.comparable && (
                    <p className="px-1 text-xs text-muted-foreground">
                        The period before these days is no longer stored in
                        full, so nothing is compared with it.
                    </p>
                )}
            </div>
        </Panel>
    );

    const top = (
        <Panel className="grid grid-cols-[minmax(0,1fr)] gap-4 p-4 sm:p-6">
            <div className="flex flex-wrap items-baseline justify-between gap-2 px-1">
                <h2 className="font-display text-xl font-extrabold tracking-[-0.02em]">
                    Top posts
                </h2>
                {topPosts.length > 0 && (
                    <button
                        type="button"
                        onClick={() =>
                            go({ view: 'posts', sort: 'engagement' })
                        }
                        className="rounded-md text-sm font-semibold text-muted-foreground outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                    >
                        See all posts
                    </button>
                )}
            </div>
            {topPosts.length > 0 ? (
                <PostsTable
                    posts={topPosts}
                    channels={channelMap}
                    timezone={range.timezone}
                    compact
                    onOpen={(post) => setOpenPost(post.id)}
                />
            ) : (
                <p className="px-1 pb-2 text-[15px] text-muted-foreground">
                    {summary && summary.posts_published > 0
                        ? 'The posts of these days have no numbers yet. They are read with the next sync.'
                        : 'Nothing was published in these days.'}
                </p>
            )}
        </Panel>
    );

    return (
        <>
            <Head title="Insights" />
            <Screen section="insights">
                {title}

                <motion.div
                    variants={fadeUp}
                    className="flex flex-wrap items-center gap-3"
                >
                    <div
                        role="group"
                        aria-label="View"
                        className="inline-flex max-w-full overflow-x-auto rounded-full bg-panel-2 p-1"
                    >
                        {VIEWS.map(({ value, label, icon: Icon }) => (
                            <button
                                key={value}
                                type="button"
                                aria-pressed={view === value}
                                data-test={`insights-view-${value}`}
                                onClick={() => go({ view: value })}
                                className={cn(
                                    'relative flex h-10 shrink-0 items-center gap-2 rounded-full px-4 text-[15px] font-semibold whitespace-nowrap outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                    view === value
                                        ? 'text-[#111]'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {view === value && (
                                    <motion.span
                                        layoutId="insights-view"
                                        transition={spring}
                                        className="absolute inset-0 rounded-full bg-insights"
                                    />
                                )}
                                <Icon className="relative size-4" />
                                <span className="relative">{label}</span>
                            </button>
                        ))}
                    </div>

                    {/* Best time reads its own window of posts, not these days. */}
                    {(view !== 'best_time' || refused) && (
                        <RangePicker
                            range={range}
                            maxDays={maxRangeDays}
                            history={history}
                            onPreset={(preset) =>
                                go({ range: preset, from: null, to: null })
                            }
                            onCustom={(from, to) =>
                                go({ range: 'custom', from, to })
                            }
                        />
                    )}

                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <button
                                type="button"
                                data-test="insights-channel-filter"
                                className={cn(
                                    'flex h-12 max-w-64 items-center gap-2 rounded-full border border-white/10 bg-panel-2 px-4 text-[15px] font-semibold outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-foreground',
                                    chosen && 'border-insights/60',
                                )}
                            >
                                {chosen && (
                                    <PlatformIcon
                                        platform={chosen.platform}
                                        size="sm"
                                    />
                                )}
                                <span className="min-w-0 truncate">
                                    {chosen ? chosen.name : 'All channels'}
                                </span>
                                <ChevronDown className="size-4 shrink-0 text-muted-foreground" />
                            </button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent
                            align="start"
                            className="max-h-80 min-w-64 overflow-y-auto"
                        >
                            <DropdownMenuItem
                                className="min-h-10 justify-between rounded-lg text-[15px]"
                                onSelect={() => go({ channel: null })}
                            >
                                All channels
                                {!chosen && <Check className="size-4" />}
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            {channels.map((channel) => (
                                <DropdownMenuItem
                                    key={channel.id}
                                    className="min-h-10 gap-2.5 rounded-lg text-[15px]"
                                    onSelect={() => go({ channel: channel.id })}
                                >
                                    <PlatformIcon
                                        platform={channel.platform}
                                        size="sm"
                                    />
                                    <span className="min-w-0 flex-1 truncate">
                                        {channel.name}
                                    </span>
                                    {chosen?.id === channel.id && (
                                        <Check className="size-4" />
                                    )}
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>

                    <span className="flex items-center gap-1.5 font-mono text-xs text-muted-foreground lg:ml-auto">
                        <Globe className="size-3.5 shrink-0" />
                        {timezoneLabel(range.timezone, now)}
                    </span>
                </motion.div>

                <ChannelNotices
                    channels={chosen ? [chosen] : channels}
                    channelsUrl={workspace ? channelsRoute().url : '#'}
                    canConnect={can('channel:connect')}
                />

                <div
                    aria-busy={loading}
                    className={cn(
                        'flex flex-col gap-8 transition-opacity',
                        loading && 'opacity-60',
                    )}
                >
                    {refused && (
                        <EmptyState
                            title="These days are outside your plan"
                            action={
                                <span className="flex flex-wrap items-center gap-3">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            go({
                                                range: '30d',
                                                from: null,
                                                to: null,
                                            })
                                        }
                                        className={pill}
                                        data-test="insights-refused-back"
                                    >
                                        Show the last 30 days
                                    </button>
                                    {can('billing:view') && workspace && (
                                        <Link
                                            href={billing(workspace).url}
                                            className="rounded-full border border-white/15 px-4 py-2 text-sm font-semibold outline-none hover:bg-white/5 focus-visible:ring-2 focus-visible:ring-foreground"
                                        >
                                            See plans
                                        </Link>
                                    )}
                                </span>
                            }
                        >
                            <span data-test="insights-refused">
                                {refused.message}
                            </span>
                        </EmptyState>
                    )}

                    {!refused && view === 'best_time' && bestTime && (
                        <BestTimeView
                            bestTime={bestTime}
                            channels={channels}
                            chosen={chosen}
                            timezone={range.timezone}
                            workspace={workspace}
                            canConfigure={can('channel:configure')}
                        />
                    )}

                    {!refused &&
                        !hasNumbers &&
                        (view === 'overview' || view === 'channels') && (
                            <EmptyState
                                title={
                                    reporting.length === 0
                                        ? 'These channels do not report numbers'
                                        : 'No numbers for these days yet'
                                }
                            >
                                {reporting.length === 0
                                    ? 'None of the connected platforms shares insights with Zenister. Connect a channel on a platform that does, such as Facebook, Instagram, LinkedIn or YouTube.'
                                    : 'Numbers are read once a day and right after a channel is connected. Nothing is made up in the meantime: this screen stays empty until the first sync is done.'}
                            </EmptyState>
                        )}

                    {hasNumbers && view === 'overview' && (
                        <>
                            {chart}
                            {top}
                        </>
                    )}

                    {hasNumbers && view === 'channels' && chosen && (
                        <>
                            <motion.div
                                variants={fadeUp}
                                className="flex flex-wrap items-center gap-4"
                            >
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    onClick={() => go({ channel: null })}
                                >
                                    <ArrowLeft />
                                    All channels
                                </Button>
                                <span className="flex min-w-0 items-center gap-3">
                                    <ChannelAvatar channel={chosen} />
                                    <span className="min-w-0">
                                        <span className="block truncate font-display text-xl font-extrabold tracking-[-0.02em]">
                                            {chosen.name}
                                        </span>
                                        <span className="block truncate text-sm text-muted-foreground">
                                            {chosen.connected
                                                ? (chosen.handle ??
                                                  platformName(chosen.platform))
                                                : 'Disconnected · history kept'}
                                        </span>
                                    </span>
                                </span>
                            </motion.div>
                            {chart}
                            {top}
                        </>
                    )}

                    {hasNumbers && view === 'channels' && !chosen && (
                        <>
                            <Panel className="grid grid-cols-[minmax(0,1fr)] gap-5 p-4 sm:p-6">
                                <div className="flex flex-wrap items-center justify-between gap-3 px-1">
                                    <h2 className="font-display text-xl font-extrabold tracking-[-0.02em]">
                                        {metricLabel(metric)} by channel
                                    </h2>
                                    <div
                                        role="group"
                                        aria-label="Metric"
                                        className="flex flex-wrap gap-1.5"
                                    >
                                        {METRICS.map(({ key, label }) => (
                                            <button
                                                key={key}
                                                type="button"
                                                aria-pressed={metric === key}
                                                onClick={() => setMetric(key)}
                                                className={cn(
                                                    'h-9 rounded-full border px-3.5 text-sm font-semibold outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                                    metric === key
                                                        ? 'border-insights/50 bg-insights/10 text-foreground'
                                                        : 'border-white/10 text-muted-foreground hover:text-foreground',
                                                )}
                                            >
                                                {label}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                                <ChannelBars
                                    metric={metric}
                                    channels={channels}
                                    rows={rowMap}
                                    onPick={(id) => go({ channel: id })}
                                />
                            </Panel>
                            <Panel className="p-4 sm:p-6">
                                <FollowerGrowth
                                    series={followerSeries}
                                    channels={channels}
                                    range={range}
                                    onPick={(id) => go({ channel: id })}
                                />
                            </Panel>
                            <Panel className="p-4 sm:p-6">
                                <ChannelsTable
                                    channels={channels}
                                    rows={rowMap}
                                    from={range.from}
                                    onPick={(id) => go({ channel: id })}
                                />
                            </Panel>
                        </>
                    )}

                    {!refused && view === 'posts' && (
                        <Panel className="grid grid-cols-[minmax(0,1fr)] gap-5 p-4 sm:p-6">
                            <div className="flex flex-wrap items-center gap-3 px-1">
                                <form
                                    role="search"
                                    onSubmit={submitSearch}
                                    className="relative min-w-0 flex-1 basis-56 sm:max-w-xs"
                                >
                                    <Search
                                        aria-hidden
                                        className="pointer-events-none absolute top-1/2 left-4 size-4 -translate-y-1/2 text-muted-foreground"
                                    />
                                    <input
                                        type="search"
                                        aria-label="Search posts"
                                        data-test="insights-search"
                                        value={search}
                                        onChange={(event) =>
                                            setSearch(event.target.value)
                                        }
                                        onBlur={() =>
                                            search.trim() !== filters.q &&
                                            go({ q: search.trim() })
                                        }
                                        placeholder="Search posts"
                                        className="h-11 w-full rounded-full border border-white/10 bg-panel-2 pr-4 pl-11 text-[15px] outline-none placeholder:text-muted-foreground/70 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80"
                                    />
                                </form>
                                <p className="text-sm text-muted-foreground sm:ml-auto">
                                    {posts.total === 0
                                        ? 'No posts'
                                        : posts.data.length < posts.total
                                          ? `Showing ${posts.data.length} of ${exact(posts.total)} posts`
                                          : posts.total === 1
                                            ? '1 post'
                                            : `${exact(posts.total)} posts`}
                                </p>
                            </div>
                            {posts.data.length > 0 ? (
                                <PostsTable
                                    posts={posts.data}
                                    channels={channelMap}
                                    timezone={range.timezone}
                                    sort={filters.sort}
                                    onSort={(sort) => go({ sort })}
                                    onOpen={(post) => setOpenPost(post.id)}
                                />
                            ) : (
                                <p className="px-1 pb-2 text-[15px] text-muted-foreground">
                                    {filters.q !== ''
                                        ? 'No published post matches that search.'
                                        : 'Nothing was published in these days.'}
                                </p>
                            )}
                            {(posts.data.length < posts.total ||
                                posts.truncated) && (
                                <p className="px-1 text-xs text-muted-foreground">
                                    {posts.truncated
                                        ? 'This range has more posts than one report reads. Pick fewer days to see them all.'
                                        : 'Export CSV has every post of these days.'}
                                </p>
                            )}
                        </Panel>
                    )}
                </div>

                <PostDrawer
                    postId={openPost}
                    onClose={() => setOpenPost(null)}
                    channels={channelMap}
                    timezone={range.timezone}
                    workspace={workspace}
                    canExport={canExport}
                />
            </Screen>
        </>
    );
}
