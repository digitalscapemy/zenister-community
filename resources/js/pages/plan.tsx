import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    CalendarDays,
    Check,
    ChevronDown,
    Globe,
    List,
    Plus,
    Rows3,
    Search,
    SearchX,
    X,
} from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useState } from 'react';
import PendingInvitationsModal from '@/components/pending-invitations-modal';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import { PageTitle } from '@/components/zen/page-title';
import { Panel } from '@/components/zen/panel';
import { PlatformIcon } from '@/components/zen/platform-icon';
import { Screen } from '@/components/zen/screen';
import { GetStarted } from '@/features/plan/get-started';
import { PlanCalendar, calendarRange } from '@/features/plan/plan-calendar';
import type { CalendarMode } from '@/features/plan/plan-calendar';
import { PlanRow } from '@/features/plan/plan-row';
import {
    errorMessage,
    getCalendar,
    getComposerData,
    isAbort,
    listPosts,
} from '@/features/posts/api';
import { menuItem, usePostActions } from '@/features/posts/post-actions';
import {
    ChannelStack,
    hasArt,
    PostArt,
    PostStatusChip,
} from '@/features/posts/post-bits';
import { isLive } from '@/features/posts/status';
import { excerpt } from '@/features/posts/text';
import {
    dayKeyOf,
    dayMonth,
    describeWall,
    isDayKey,
    relativeDay,
    timeOf,
    timezoneLabel,
    todayKey,
    wallTime,
    weekdayShort,
} from '@/features/posts/time';

/** "Today" / "Tomorrow", else "Sat 5 Dec" (with the year when it is not this one). */
function dayLabel(day: string, today: string): string {
    const year =
        day.slice(0, 4) !== today.slice(0, 4) ? ` ${day.slice(0, 4)}` : '';

    return (
        relativeDay(day, today) ??
        `${weekdayShort(day)} ${dayMonth(day)}${year}`
    );
}
import { useCan } from '@/hooks/use-can';
import { ease, fadeUp, lift, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { channels as channelsRoute } from '@/routes';
import { create as newBatch } from '@/routes/batches';
import { create as newPost, edit as editPost } from '@/routes/posts';
import type {
    CalendarPost,
    ComposerChannel,
    PendingInvitation,
    Post,
    PostListResponse,
    PostListStatus,
} from '@/types';

type Props = {
    pendingInvitations?: PendingInvitation[];
    /** Channels connected to the current workspace. */
    connectedChannels?: number;
    /** The workspace's IANA timezone. */
    timezone?: string;
};

type View = 'list' | 'calendar';
type StatusFilter = 'all' | PostListStatus;

const VIEW_KEY = 'zenister:plan:view';
const MODE_KEY = 'zenister:plan:calendar';
const PAGE_SIZE = 30;

const STATUSES: { value: StatusFilter; label: string }[] = [
    { value: 'all', label: 'All' },
    { value: 'draft', label: 'Drafts' },
    { value: 'scheduled', label: 'Scheduled' },
    { value: 'published', label: 'Published' },
    { value: 'failed', label: 'Failed' },
    { value: 'held', label: 'On hold' },
];

function greeting(hour: number): string {
    if (hour < 12) {
        return 'Good morning,';
    }

    if (hour < 18) {
        return 'Good afternoon,';
    }

    return 'Good evening,';
}

function stored(key: string): string | null {
    try {
        return window.localStorage.getItem(key);
    } catch {
        return null;
    }
}

function remember(key: string, value: string): void {
    try {
        window.localStorage.setItem(key, value);
    } catch {
        // Private mode: the choice lasts for this visit only.
    }
}

/** What the address asks for, falling back to what this browser remembers. */
function initial() {
    const query =
        typeof window === 'undefined'
            ? new URLSearchParams()
            : new URLSearchParams(window.location.search);
    const view = query.get('view') ?? stored(VIEW_KEY);
    const mode = query.get('range') ?? stored(MODE_KEY);
    const status = query.get('status');
    const date = query.get('date');

    return {
        view: (view === 'calendar' ? 'calendar' : 'list') as View,
        mode: (mode === 'week' ? 'week' : 'month') as CalendarMode,
        status: (STATUSES.some((item) => item.value === status)
            ? status
            : 'all') as StatusFilter,
        channels: (query.get('channel') ?? '').split(',').filter(Boolean),
        search: query.get('q') ?? '',
        date: isDayKey(date) ? date : null,
    };
}

type ListState = {
    /** The filters these posts answer. */
    key: string;
    data: PostListResponse | null;
    error: string | null;
};

type CalendarState = {
    key: string;
    posts: CalendarPost[];
    truncated: boolean;
    error: string | null;
};

export default function Plan({
    pendingInvitations = [],
    connectedChannels = 0,
    timezone = 'UTC',
}: Props) {
    const { currentTeam, auth } = usePage().props;
    const firstName = auth.user.name.trim().split(/\s+/)[0] || 'there';
    const can = useCan();
    const workspace = currentTeam?.slug ?? '';
    const canWrite = can('post:draft');

    const [start] = useState(initial);
    const [showInvitations, setShowInvitations] = useState(
        pendingInvitations.length > 0,
    );
    const [now] = useState(() => new Date());
    const today = todayKey(timezone, now);

    const [view, setView] = useState<View>(start.view);
    const [mode, setMode] = useState<CalendarMode>(start.mode);
    const [anchor, setAnchor] = useState(start.date ?? today);
    const [status, setStatus] = useState<StatusFilter>(start.status);
    const [channelFilter, setChannelFilter] = useState<string[]>(
        start.channels,
    );
    const [search, setSearch] = useState(start.search);
    const [query, setQuery] = useState(start.search);
    /** Bumped to ask the server again with the same filters. */
    const [version, setVersion] = useState(0);
    const [pageSize, setPageSize] = useState(PAGE_SIZE);

    const [channels, setChannels] = useState<ComposerChannel[] | null>(null);
    const [list, setList] = useState<ListState>({
        key: '',
        data: null,
        error: null,
    });
    const [loadingMore, setLoadingMore] = useState(false);
    const [calendar, setCalendar] = useState<CalendarState>({
        key: '',
        posts: [],
        truncated: false,
        error: null,
    });
    const [nextUp, setNextUp] = useState<Post | null>(null);
    /** When the list was last read, to tell which posts are due. */
    const [clock, setClock] = useState(() => Date.now());

    const actions = usePostActions({
        workspace,
        timezone,
        onChange: (changed, id) => {
            // Show the outcome at once; the server is asked again right after.
            const patch = <T extends Post>(posts: T[]): T[] =>
                changed === null
                    ? posts.filter((post) => post.id !== id)
                    : posts.map((post) =>
                          post.id === id ? { ...post, ...changed } : post,
                      );
            const instant =
                changed?.scheduled_at ??
                changed?.published_at ??
                changed?.sort_at ??
                null;

            setList((current) =>
                current.data
                    ? {
                          ...current,
                          data: {
                              ...current.data,
                              data: patch(current.data.data),
                          },
                      }
                    : current,
            );
            setCalendar((current) => ({
                ...current,
                posts: patch(current.posts)
                    .map((post) =>
                        post.id === id
                            ? {
                                  ...post,
                                  local_date: instant
                                      ? dayKeyOf(instant, timezone)
                                      : null,
                                  local_time: instant
                                      ? timeOf(instant, timezone)
                                      : null,
                              }
                            : post,
                    )
                    // A post that lost its time is not on a calendar.
                    .filter(
                        (post) =>
                            post.scheduled_at !== null ||
                            post.published_at !== null,
                    ),
            }));
            setNextUp((current) =>
                current?.id !== id
                    ? current
                    : changed?.status === 'scheduled'
                      ? changed
                      : null,
            );
            setVersion((value) => value + 1);
        },
    });

    // Search waits until typing pauses.
    useEffect(() => {
        const timer = window.setTimeout(() => setQuery(search.trim()), 300);

        return () => window.clearTimeout(timer);
    }, [search]);

    const channelKey = channelFilter.join(',');
    const filterKey = `${status}|${channelKey}|${query}`;
    const listKey = filterKey;
    const range = calendarRange(mode, anchor);
    const calendarKey = `${filterKey}|${range.from}|${range.to}`;

    // The filters live in the address, so a link shows the same Plan.
    useEffect(() => {
        const params = new URLSearchParams();

        if (view === 'calendar') {
            params.set('view', 'calendar');
            params.set('range', mode);

            if (anchor !== today) {
                params.set('date', anchor);
            }
        }

        if (status !== 'all') {
            params.set('status', status);
        }

        if (channelKey) {
            params.set('channel', channelKey);
        }

        if (query) {
            params.set('q', query);
        }

        const current = new URLSearchParams(window.location.search);

        // Compared whatever the order: the router sorts the query its own way.
        params.sort();
        current.sort();

        if (params.toString() !== current.toString()) {
            router.replace({
                url: `${window.location.pathname}${params.size > 0 ? `?${params}` : ''}`,
                preserveState: true,
                preserveScroll: true,
            });
        }
    }, [view, mode, anchor, today, status, channelKey, query]);

    // Channels for the filter (the same list the composer offers).
    useEffect(() => {
        if (!workspace) {
            return;
        }

        const controller = new AbortController();

        getComposerData(workspace, controller.signal)
            .then((data) => setChannels(data.channels))
            .catch(() => undefined);

        return () => controller.abort();
    }, [workspace]);

    useEffect(() => {
        if (!workspace) {
            return;
        }

        const controller = new AbortController();

        listPosts(
            workspace,
            {
                status: status === 'all' ? undefined : status,
                channel: channelKey || undefined,
                q: query || undefined,
                limit: pageSize,
            },
            controller.signal,
        )
            .then((data) => {
                setList({ key: listKey, data, error: null });
                setClock(Date.now());
                setLoadingMore(false);
            })
            .catch((error: unknown) => {
                if (!isAbort(error)) {
                    setLoadingMore(false);
                    setList((current) => ({
                        key: listKey,
                        data: current.key === listKey ? current.data : null,
                        error: errorMessage(error),
                    }));
                }
            });

        return () => controller.abort();
    }, [workspace, status, channelKey, query, listKey, version, pageSize]);

    useEffect(() => {
        if (!workspace || view !== 'calendar') {
            return;
        }

        const controller = new AbortController();

        getCalendar(
            workspace,
            {
                from: range.from,
                to: range.to,
                status: status === 'all' ? undefined : status,
                channel: channelKey || undefined,
                q: query || undefined,
            },
            controller.signal,
        )
            .then((data) =>
                setCalendar({
                    key: calendarKey,
                    posts: data.data,
                    truncated: data.truncated,
                    error: null,
                }),
            )
            .catch((error: unknown) => {
                if (!isAbort(error)) {
                    setCalendar((current) => ({
                        ...current,
                        key: calendarKey,
                        error: errorMessage(error),
                    }));
                }
            });

        return () => controller.abort();
    }, [
        workspace,
        view,
        range.from,
        range.to,
        status,
        channelKey,
        query,
        calendarKey,
        version,
    ]);

    // The next post to go out, for the card on top.
    useEffect(() => {
        if (!workspace) {
            return;
        }

        const controller = new AbortController();

        listPosts(
            workspace,
            { status: 'scheduled', from: today, order: 'asc', limit: 1 },
            controller.signal,
        )
            .then((data) => setNextUp(data.data[0] ?? null))
            .catch(() => undefined);

        return () => controller.abort();
    }, [workspace, today, version]);

    const posts = list.data?.data ?? [];
    const counts = list.data?.counts ?? null;
    const listLoading = list.key !== listKey;
    const filtered = status !== 'all' || channelKey !== '' || query !== '';

    // While something is going out, keep asking how it went.
    const due = (post: Post) => isLive(post, clock);
    const live =
        posts.some(due) ||
        (view === 'calendar' && calendar.posts.some(due)) ||
        (nextUp !== null && due(nextUp));

    useEffect(() => {
        if (!live) {
            return;
        }

        const timer = window.setTimeout(
            () => setVersion((value) => value + 1),
            5000,
        );

        return () => window.clearTimeout(timer);
    }, [live, version]);

    const showMore = () => {
        const cursor = list.data?.next_cursor;

        if (!cursor || loadingMore) {
            return;
        }

        setLoadingMore(true);

        // Up to 100 posts come in one request, which also keeps a later
        // refresh showing everything on screen; beyond that, pages are added.
        if (pageSize < 100) {
            setPageSize(Math.min(100, pageSize + PAGE_SIZE));

            return;
        }

        listPosts(workspace, {
            status: status === 'all' ? undefined : status,
            channel: channelKey || undefined,
            q: query || undefined,
            limit: PAGE_SIZE,
            cursor,
        })
            .then((more) =>
                setList((current) =>
                    current.key === listKey && current.data
                        ? {
                              ...current,
                              data: {
                                  ...more,
                                  data: [...current.data.data, ...more.data],
                              },
                          }
                        : current,
                ),
            )
            .catch((error: unknown) =>
                setList((current) => ({
                    ...current,
                    error: errorMessage(error),
                })),
            )
            .finally(() => setLoadingMore(false));
    };

    const clearFilters = () => {
        setStatus('all');
        setChannelFilter([]);
        setSearch('');
        setQuery('');
    };

    const pickView = (next: View) => {
        setView(next);
        remember(VIEW_KEY, next);
    };

    const pickMode = (next: CalendarMode) => {
        setMode(next);
        remember(MODE_KEY, next);
    };

    // Nothing written in this workspace at all: the first-run steps.
    const firstRun =
        !filtered &&
        list.data !== null &&
        list.key === listKey &&
        (counts?.all ?? 0) === 0;

    const groups: { day: string; posts: Post[] }[] = [];

    for (const post of posts) {
        const day = dayKeyOf(
            post.sort_at ?? post.created_at ?? now.toISOString(),
            timezone,
        );
        const last = groups[groups.length - 1];

        if (last?.day === day) {
            last.posts.push(post);
        } else {
            groups.push({ day, posts: [post] });
        }
    }

    const chosenChannels = (channels ?? []).filter((channel) =>
        channelFilter.includes(channel.id),
    );

    return (
        <>
            <Head title="Plan" />
            <PendingInvitationsModal
                invitations={pendingInvitations}
                open={pendingInvitations.length > 0 && showInvitations}
                onOpenChange={setShowInvitations}
            />
            <Screen section="plan">
                <PageTitle
                    lead={firstRun ? 'Welcome,' : greeting(now.getHours())}
                    accent={firstName}
                >
                    {canWrite && (
                        <Button asChild size="lg" variant="secondary">
                            <Link href={newBatch().url} data-test="new-batch">
                                <Rows3 className="size-5" />
                                Batch
                            </Link>
                        </Button>
                    )}
                    {canWrite && (
                        <Button asChild size="lg">
                            <Link href={newPost().url} data-test="new-post">
                                <Plus className="size-5" />
                                New post
                            </Link>
                        </Button>
                    )}
                </PageTitle>

                {list.data === null && list.error === null && (
                    <Panel className="grid h-40 place-items-center">
                        <Spinner className="size-6 text-muted-foreground" />
                        <span className="sr-only">Loading your posts</span>
                    </Panel>
                )}

                {firstRun && (
                    <GetStarted
                        workspace={workspace}
                        connectedChannels={connectedChannels}
                        canWrite={canWrite}
                    />
                )}

                {!firstRun && (list.data !== null || list.error !== null) && (
                    <>
                        <AnimatePresence initial={false}>
                            {nextUp && !filtered && (
                                <NextUp
                                    key={nextUp.id}
                                    post={nextUp}
                                    workspace={workspace}
                                    timezone={timezone}
                                    today={today}
                                    onMove={() =>
                                        actions.ask('reschedule', nextUp)
                                    }
                                />
                            )}
                        </AnimatePresence>

                        <motion.section
                            variants={fadeUp}
                            aria-label="Posts"
                            className="grid gap-5"
                        >
                            <div className="flex flex-wrap items-center gap-x-3 gap-y-3">
                                <div
                                    role="group"
                                    aria-label="View"
                                    className="inline-flex rounded-full bg-panel-2 p-1"
                                >
                                    {(
                                        [
                                            ['list', 'List', List],
                                            [
                                                'calendar',
                                                'Calendar',
                                                CalendarDays,
                                            ],
                                        ] as const
                                    ).map(([value, label, Icon]) => (
                                        <button
                                            key={value}
                                            type="button"
                                            aria-pressed={view === value}
                                            data-test={`view-${value}`}
                                            onClick={() => pickView(value)}
                                            className={cn(
                                                'relative flex h-10 items-center gap-2 rounded-full px-4 text-[15px] font-semibold outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                                view === value
                                                    ? 'text-primary-foreground'
                                                    : 'text-muted-foreground hover:text-foreground',
                                            )}
                                        >
                                            {view === value && (
                                                <motion.span
                                                    layoutId="plan-view"
                                                    transition={spring}
                                                    className="absolute inset-0 rounded-full bg-plan"
                                                />
                                            )}
                                            <Icon className="relative size-4" />
                                            <span className="relative">
                                                {label}
                                            </span>
                                        </button>
                                    ))}
                                </div>

                                <div className="relative min-w-0 flex-1 basis-56 sm:max-w-xs">
                                    <Search
                                        aria-hidden
                                        className="pointer-events-none absolute top-1/2 left-4 size-4 -translate-y-1/2 text-muted-foreground"
                                    />
                                    <input
                                        type="search"
                                        aria-label="Search posts"
                                        data-test="plan-search"
                                        value={search}
                                        onChange={(event) =>
                                            setSearch(event.target.value)
                                        }
                                        placeholder="Search posts"
                                        className="h-12 w-full rounded-full border border-white/10 bg-panel-2 pr-4 pl-11 text-[15px] outline-none placeholder:text-muted-foreground/70 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80"
                                    />
                                </div>

                                {(channels?.length ?? 0) > 0 && (
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <button
                                                type="button"
                                                data-test="plan-channel-filter"
                                                className={cn(
                                                    'flex h-12 items-center gap-2 rounded-full border border-white/10 bg-panel-2 px-4 text-[15px] font-semibold outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-foreground',
                                                    channelFilter.length > 0 &&
                                                        'border-plan/60',
                                                )}
                                            >
                                                {chosenChannels.length === 0
                                                    ? 'All channels'
                                                    : chosenChannels.length ===
                                                        1
                                                      ? chosenChannels[0].name
                                                      : `${chosenChannels.length} channels`}
                                                <ChevronDown className="size-4 text-muted-foreground" />
                                            </button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent
                                            align="end"
                                            className="max-h-80 min-w-64 overflow-y-auto"
                                        >
                                            {(channels ?? []).map((channel) => (
                                                <DropdownMenuCheckboxItem
                                                    key={channel.id}
                                                    className="min-h-10 gap-2.5 rounded-lg text-[15px]"
                                                    checked={channelFilter.includes(
                                                        channel.id,
                                                    )}
                                                    onSelect={(event) =>
                                                        event.preventDefault()
                                                    }
                                                    onCheckedChange={(
                                                        checked,
                                                    ) =>
                                                        setChannelFilter(
                                                            (current) =>
                                                                checked
                                                                    ? [
                                                                          ...current,
                                                                          channel.id,
                                                                      ]
                                                                    : current.filter(
                                                                          (
                                                                              id,
                                                                          ) =>
                                                                              id !==
                                                                              channel.id,
                                                                      ),
                                                        )
                                                    }
                                                >
                                                    <PlatformIcon
                                                        platform={
                                                            channel.platform
                                                        }
                                                        size="sm"
                                                    />
                                                    <span className="min-w-0 truncate">
                                                        {channel.name}
                                                    </span>
                                                </DropdownMenuCheckboxItem>
                                            ))}
                                            {channelFilter.length > 0 && (
                                                <>
                                                    <DropdownMenuSeparator />
                                                    <DropdownMenuItem
                                                        className={menuItem}
                                                        onSelect={() =>
                                                            setChannelFilter([])
                                                        }
                                                    >
                                                        <X />
                                                        Show all channels
                                                    </DropdownMenuItem>
                                                </>
                                            )}
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                )}

                                <span
                                    data-test="plan-timezone"
                                    className="flex items-center gap-1.5 font-mono text-xs text-muted-foreground lg:ml-auto"
                                >
                                    <Globe className="size-3.5 shrink-0" />
                                    {timezoneLabel(timezone, now)}
                                </span>
                            </div>

                            <div
                                role="group"
                                aria-label="Filter by status"
                                className="-mx-4 flex [scrollbar-width:none] gap-2 overflow-x-auto px-4 pb-1 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0"
                            >
                                {STATUSES.map((item) => {
                                    const count = counts?.[item.value];
                                    const active = status === item.value;

                                    return (
                                        <button
                                            key={item.value}
                                            type="button"
                                            aria-pressed={active}
                                            data-test={`status-${item.value}`}
                                            onClick={() =>
                                                setStatus(item.value)
                                            }
                                            className={cn(
                                                'flex h-10 shrink-0 items-center gap-2 rounded-full border px-4 text-sm font-semibold transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground focus-visible:ring-offset-2 focus-visible:ring-offset-background',
                                                active
                                                    ? 'border-transparent bg-foreground text-background'
                                                    : 'border-white/10 bg-panel-2 text-foreground hover:bg-accent',
                                            )}
                                        >
                                            {active && (
                                                <Check className="size-3.5" />
                                            )}
                                            {item.label}
                                            {count !== undefined && (
                                                <span
                                                    className={cn(
                                                        'font-mono text-xs',
                                                        active
                                                            ? 'text-background/70'
                                                            : 'text-muted-foreground',
                                                    )}
                                                >
                                                    {count}
                                                </span>
                                            )}
                                        </button>
                                    );
                                })}
                            </div>

                            <AnimatePresence mode="wait" initial={false}>
                                {view === 'list' ? (
                                    <motion.div
                                        key="list"
                                        initial={{ opacity: 0, y: 8 }}
                                        animate={{
                                            opacity: 1,
                                            y: 0,
                                            transition: ease,
                                        }}
                                        exit={{
                                            opacity: 0,
                                            transition: { duration: 0.1 },
                                        }}
                                        data-test="plan-list"
                                        aria-busy={listLoading}
                                        className={cn(
                                            'grid gap-6 transition-opacity',
                                            listLoading &&
                                                list.data !== null &&
                                                'opacity-60',
                                        )}
                                    >
                                        {list.error && (
                                            <div
                                                role="alert"
                                                className="flex flex-wrap items-center gap-3 rounded-[20px] border border-bad/40 bg-bad/10 px-4 py-3 text-[15px] font-medium text-bad"
                                            >
                                                <span className="min-w-0 flex-1 basis-52">
                                                    {list.error}
                                                </span>
                                                <Button
                                                    size="sm"
                                                    variant="secondary"
                                                    onClick={() =>
                                                        setVersion(
                                                            (value) =>
                                                                value + 1,
                                                        )
                                                    }
                                                >
                                                    Try again
                                                </Button>
                                            </div>
                                        )}

                                        {groups.length === 0 &&
                                            !listLoading &&
                                            !list.error && (
                                                <Panel
                                                    data-test="plan-no-match"
                                                    className="flex flex-col items-center gap-3 px-6 py-12 text-center"
                                                >
                                                    <SearchX className="size-8 text-muted-foreground" />
                                                    <h2 className="font-display text-2xl font-extrabold tracking-[-0.02em]">
                                                        No posts match
                                                    </h2>
                                                    <p className="max-w-[44ch] text-[15px] text-muted-foreground">
                                                        Nothing fits these
                                                        filters. Clear them to
                                                        see every post.
                                                    </p>
                                                    <Button
                                                        variant="secondary"
                                                        onClick={clearFilters}
                                                    >
                                                        Clear filters
                                                    </Button>
                                                </Panel>
                                            )}

                                        {groups.length > 0 && (
                                            <ul
                                                data-test="plan-posts"
                                                className="grid gap-2.5 md:grid-cols-2 md:gap-3 xl:grid-cols-3"
                                            >
                                                <AnimatePresence
                                                    initial={false}
                                                >
                                                    {groups.flatMap((group) =>
                                                        group.posts.map(
                                                            (post, index) => (
                                                                <PlanRow
                                                                    key={
                                                                        post.id
                                                                    }
                                                                    post={post}
                                                                    workspace={
                                                                        workspace
                                                                    }
                                                                    timezone={
                                                                        timezone
                                                                    }
                                                                    actions={
                                                                        actions
                                                                    }
                                                                    day={{
                                                                        label: dayLabel(
                                                                            group.day,
                                                                            today,
                                                                        ),
                                                                        first:
                                                                            index ===
                                                                            0,
                                                                    }}
                                                                />
                                                            ),
                                                        ),
                                                    )}
                                                </AnimatePresence>
                                            </ul>
                                        )}

                                        {list.data?.next_cursor && (
                                            <Button
                                                variant="secondary"
                                                data-test="plan-more"
                                                disabled={loadingMore}
                                                onClick={showMore}
                                                className="justify-self-center"
                                            >
                                                {loadingMore && <Spinner />}
                                                Show more
                                            </Button>
                                        )}
                                    </motion.div>
                                ) : (
                                    <motion.div
                                        key="calendar"
                                        initial={{ opacity: 0, y: 8 }}
                                        animate={{
                                            opacity: 1,
                                            y: 0,
                                            transition: ease,
                                        }}
                                        exit={{
                                            opacity: 0,
                                            transition: { duration: 0.1 },
                                        }}
                                    >
                                        <PlanCalendar
                                            mode={mode}
                                            anchor={anchor}
                                            today={today}
                                            workspace={workspace}
                                            timezone={timezone}
                                            posts={calendar.posts}
                                            loading={
                                                calendar.key !== calendarKey
                                            }
                                            error={calendar.error}
                                            truncated={calendar.truncated}
                                            canWrite={canWrite}
                                            actions={actions}
                                            onAnchor={setAnchor}
                                            onMode={pickMode}
                                            onRetry={() =>
                                                setVersion((value) => value + 1)
                                            }
                                        />
                                    </motion.div>
                                )}
                            </AnimatePresence>
                        </motion.section>

                        {connectedChannels === 0 && (
                            <p className="text-[15px] text-muted-foreground">
                                No channel is connected yet, so posts can only
                                be saved as drafts.{' '}
                                <Link
                                    href={channelsRoute().url}
                                    className="font-semibold text-foreground underline underline-offset-4 outline-none focus-visible:ring-2 focus-visible:ring-foreground"
                                >
                                    Connect a channel
                                </Link>
                            </p>
                        )}
                    </>
                )}
            </Screen>
            {actions.dialogs}
        </>
    );
}

/** The next post that goes out: the biggest thing on Plan. */
function NextUp({
    post,
    workspace: _workspace,
    timezone,
    today,
    onMove,
}: {
    post: Post;
    workspace: string;
    timezone: string;
    today: string;
    onMove: () => void;
}) {
    const when = post.scheduled_at
        ? describeWall(wallTime(post.scheduled_at, timezone), today)
        : null;

    return (
        <motion.section
            layout
            variants={fadeUp}
            initial="hidden"
            animate="show"
            exit={{ opacity: 0, transition: { duration: 0.12 } }}
            aria-label="Next post"
            data-test="plan-next-up"
            className={cn(
                'relative grid items-center gap-x-5 gap-y-4 overflow-hidden rounded-[22px] border border-white/10 bg-panel/85 p-5 backdrop-blur-xl',
                hasArt(post)
                    ? 'grid-cols-[auto_minmax(0,1fr)] md:grid-cols-[auto_minmax(0,1fr)_auto]'
                    : 'grid-cols-[minmax(0,1fr)] md:grid-cols-[minmax(0,1fr)_auto]',
            )}
        >
            <div
                aria-hidden
                className="pointer-events-none absolute -top-24 -left-10 size-64 rounded-full opacity-30 blur-3xl"
                style={{
                    background:
                        'radial-gradient(circle, var(--color-plan), transparent 70%)',
                }}
            />
            {hasArt(post) && (
                <motion.div {...lift} className="relative">
                    <PostArt post={post} className="h-[140px] w-28" />
                </motion.div>
            )}
            <div className="relative min-w-0">
                <p className="flex flex-wrap items-center gap-x-2.5 gap-y-1.5 text-xs font-semibold tracking-[0.08em] text-plan uppercase">
                    <span>Next up{when ? ` · ${when}` : ''}</span>
                    <PostStatusChip
                        post={post}
                        size="sm"
                        className="tracking-normal normal-case"
                    />
                </p>
                <p className="mt-2 line-clamp-3 font-display text-[clamp(1.25rem,2.6vw,1.75rem)] leading-[1.15] font-extrabold tracking-[-0.02em] text-balance break-words">
                    {excerpt(post.text, 160) || 'No text yet'}
                </p>
                <div className="mt-2.5 flex items-center gap-2.5 text-[13px] text-muted-foreground">
                    <ChannelStack targets={post.targets} />
                    <span>
                        {post.targets.length === 1
                            ? post.targets[0].channel.name
                            : `${post.targets.length} channels`}
                    </span>
                </div>
            </div>
            <div className="relative col-span-2 flex flex-wrap gap-2 md:col-span-1 md:flex-col">
                <Button asChild>
                    <Link href={editPost({ post: post.id }).url}>
                        {post.can.update ? 'Edit post' : 'Open post'}
                    </Link>
                </Button>
                {post.can.reschedule && (
                    <Button variant="secondary" onClick={onMove}>
                        Change time
                    </Button>
                )}
            </div>
        </motion.section>
    );
}
