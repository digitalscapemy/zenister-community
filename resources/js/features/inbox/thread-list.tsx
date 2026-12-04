import {
    AlarmClock,
    Check,
    CheckCheck,
    Inbox as InboxIcon,
    MailOpen,
    RotateCcw,
    Search,
    SearchX,
    SlidersHorizontal,
    UserRound,
    X,
} from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useState } from 'react';
import type { RefObject } from 'react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import { PlatformIcon } from '@/components/zen/platform-icon';
import { ease, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { Chip, KindLabel, PersonAvatar, Stars } from './bits';
import {
    initialsOf,
    KIND_FILTERS,
    personName,
    shortAgo,
    snoozeTime,
} from './format';
import { SnoozeMenu } from './snooze-menu';
import type {
    InboxChannel,
    InboxMember,
    InboxThread,
    ThreadFilters,
    ThreadPlace,
} from './types';
import { DEFAULT_FILTERS } from './use-inbox';
import type { Inbox } from './use-inbox';

const PLACES: { value: ThreadPlace; label: string }[] = [
    { value: 'open', label: 'Open' },
    { value: 'snoozed', label: 'Snoozed' },
    { value: 'done', label: 'Done' },
];

const EMPTY: Record<ThreadPlace, { title: string; text: string }> = {
    open: {
        title: 'All caught up',
        text: 'Every conversation has been answered. New comments, messages, reviews and mentions land here.',
    },
    snoozed: {
        title: 'Nothing snoozed',
        text: 'A conversation you snooze waits here until its time, or until the person writes again.',
    },
    done: {
        title: 'Nothing done yet',
        text: 'Conversations you mark as done are kept here.',
    },
};

const menuItem = 'rounded-xl py-2.5 pr-3 text-[15px]';

type Props = {
    inbox: Inbox;
    /** Channels whose inbox works: the choices of the channel filter. */
    channels: InboxChannel[];
    members: InboxMember[];
    me: number;
    can: {
        /** Assign anyone, change any status. */
        assignAny: boolean;
        /** Take a free conversation, work on your own. */
        assignSelf: boolean;
    };
    searchRef: RefObject<HTMLInputElement | null>;
    className?: string;
};

/** How many of the filters in the "Filter" menu are on. */
function menuFilters(filters: ThreadFilters): number {
    return (
        Number(filters.assignee !== DEFAULT_FILTERS.assignee) +
        Number(filters.unread) +
        Number(filters.channel !== null)
    );
}

function isFiltered(filters: ThreadFilters): boolean {
    return (
        filters.kind !== DEFAULT_FILTERS.kind ||
        menuFilters(filters) > 0 ||
        filters.q.trim() !== ''
    );
}

/**
 * The left side of the Inbox: where to look (Open, Snoozed, Done), search,
 * the kind of conversation, and one "Filter" menu for the rest; below
 * them the conversations, which can be ticked to change many at once.
 */
export function ThreadList({
    inbox,
    channels,
    members,
    me,
    can,
    searchRef,
    className,
}: Props) {
    const { filters, setFilters, list, selected, picked } = inbox;
    const [selecting, setSelecting] = useState(false);
    const set = (changes: Partial<ThreadFilters>) =>
        setFilters({ ...filters, ...changes });
    const filtered = isFiltered(filters);
    const inMenu = menuFilters(filters);
    const channel = channels.find((item) => item.id === filters.channel);
    const canBulk = can.assignAny || can.assignSelf;
    const ticking = canBulk && (selecting || picked.length > 0);
    const shown = list.threads ?? [];

    return (
        <section
            aria-label="Conversations"
            className={cn(
                'flex min-h-0 flex-col overflow-hidden rounded-[20px] border border-white/10 bg-panel/85 backdrop-blur-xl',
                className,
            )}
        >
            <div className="grid grid-cols-[minmax(0,1fr)] gap-2 border-b border-white/10 p-3">
                <div className="flex flex-wrap items-center gap-2">
                    <div
                        role="group"
                        aria-label="Status"
                        className="inline-flex rounded-full bg-panel-2 p-1"
                    >
                        {PLACES.map(({ value, label }) => (
                            <button
                                key={value}
                                type="button"
                                aria-pressed={filters.status === value}
                                data-test={`inbox-status-${value}`}
                                onClick={() => set({ status: value })}
                                className={cn(
                                    'relative flex h-8 items-center gap-1.5 rounded-full px-3 text-sm font-semibold outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                    filters.status === value
                                        ? 'text-primary-foreground'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {filters.status === value && (
                                    <motion.span
                                        layoutId="inbox-status"
                                        transition={spring}
                                        className="absolute inset-0 rounded-full bg-inbox"
                                    />
                                )}
                                <span className="relative">{label}</span>
                                {value !== 'done' &&
                                    list.counts !== null &&
                                    list.counts[value] > 0 && (
                                        <span className="relative font-mono text-xs opacity-80">
                                            {list.counts[value]}
                                        </span>
                                    )}
                            </button>
                        ))}
                    </div>

                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <button
                                type="button"
                                data-test="inbox-filter"
                                className={cn(
                                    'ml-auto flex h-10 items-center gap-2 rounded-full border px-3.5 text-sm font-semibold outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                    inMenu > 0
                                        ? 'border-inbox bg-inbox text-primary-foreground'
                                        : 'border-white/10 bg-panel-2 text-muted-foreground hover:text-foreground',
                                )}
                            >
                                <SlidersHorizontal
                                    aria-hidden
                                    className="size-4"
                                />
                                Filter
                                {inMenu > 0 && (
                                    <span className="font-mono text-xs">
                                        {inMenu}
                                    </span>
                                )}
                            </button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent
                            align="end"
                            className="max-h-[70vh] w-72 overflow-y-auto rounded-2xl border-white/10 bg-panel-2 p-1.5"
                        >
                            <DropdownMenuCheckboxItem
                                checked={filters.assignee === 'me'}
                                data-test="inbox-filter-mine"
                                onSelect={(event) => event.preventDefault()}
                                onCheckedChange={(on) =>
                                    set({ assignee: on ? 'me' : 'anyone' })
                                }
                                className={menuItem}
                            >
                                Assigned to me
                                {list.counts !== null &&
                                    list.counts.mine > 0 && (
                                        <span className="ml-auto font-mono text-xs text-muted-foreground">
                                            {list.counts.mine}
                                        </span>
                                    )}
                            </DropdownMenuCheckboxItem>
                            <DropdownMenuCheckboxItem
                                checked={filters.unread}
                                data-test="inbox-filter-unread"
                                onSelect={(event) => event.preventDefault()}
                                onCheckedChange={(on) => set({ unread: on })}
                                className={menuItem}
                            >
                                Unread only
                                {list.counts !== null &&
                                    list.counts.unread > 0 && (
                                        <span
                                            data-test="inbox-unread-count"
                                            className="ml-auto font-mono text-xs text-muted-foreground"
                                        >
                                            {list.counts.unread}
                                        </span>
                                    )}
                            </DropdownMenuCheckboxItem>

                            {channels.length > 1 && (
                                <>
                                    <DropdownMenuSeparator className="bg-white/10" />
                                    <DropdownMenuLabel className="px-3 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                        Channel
                                    </DropdownMenuLabel>
                                    <DropdownMenuRadioGroup
                                        value={filters.channel ?? ''}
                                        onValueChange={(value) =>
                                            set({ channel: value || null })
                                        }
                                        data-test="inbox-filter-channel"
                                    >
                                        <DropdownMenuRadioItem
                                            value=""
                                            className={menuItem}
                                        >
                                            All channels
                                        </DropdownMenuRadioItem>
                                        {channels.map((item) => (
                                            <DropdownMenuRadioItem
                                                key={item.id}
                                                value={item.id}
                                                className={cn(
                                                    menuItem,
                                                    'gap-2.5',
                                                )}
                                            >
                                                <PlatformIcon
                                                    platform={item.platform}
                                                    size="sm"
                                                />
                                                <span className="truncate">
                                                    {item.name}
                                                </span>
                                            </DropdownMenuRadioItem>
                                        ))}
                                    </DropdownMenuRadioGroup>
                                </>
                            )}

                            {(canBulk || inMenu > 0) && (
                                <DropdownMenuSeparator className="bg-white/10" />
                            )}
                            {canBulk && (
                                <DropdownMenuItem
                                    data-test="inbox-select-mode"
                                    onSelect={() => {
                                        if (ticking) {
                                            inbox.setPicked([]);
                                        }

                                        setSelecting(!ticking);
                                    }}
                                    className="gap-2.5 rounded-xl px-3 py-2.5 text-[15px]"
                                >
                                    <CheckCheck className="size-4" />
                                    {ticking
                                        ? 'Stop selecting'
                                        : 'Select conversations'}
                                </DropdownMenuItem>
                            )}
                            {inMenu > 0 && (
                                <DropdownMenuItem
                                    data-test="inbox-filter-clear"
                                    onSelect={() =>
                                        set({
                                            assignee: DEFAULT_FILTERS.assignee,
                                            unread: false,
                                            channel: null,
                                        })
                                    }
                                    className="gap-2.5 rounded-xl px-3 py-2.5 text-[15px]"
                                >
                                    <X className="size-4" />
                                    Clear these filters
                                </DropdownMenuItem>
                            )}
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>

                <div className="relative">
                    <Search
                        aria-hidden
                        className="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground"
                    />
                    <input
                        ref={searchRef}
                        type="search"
                        aria-label="Search conversations"
                        data-test="inbox-search"
                        value={filters.q}
                        onChange={(event) => set({ q: event.target.value })}
                        placeholder="Search people and messages"
                        className="h-10 w-full rounded-full border border-white/10 bg-panel-2 pr-4 pl-10 text-[15px] outline-none placeholder:text-muted-foreground/70 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80"
                    />
                </div>

                {/* One row that scrolls sideways, so five kinds never push the list down. */}
                <div
                    role="group"
                    aria-label="Kind"
                    className="flex flex-wrap gap-1.5"
                >
                    {KIND_FILTERS.map(({ value, label }) => (
                        <Chip
                            key={value}
                            small
                            active={filters.kind === value}
                            onClick={() => set({ kind: value })}
                            data-test={`inbox-kind-${value}`}
                        >
                            {label}
                        </Chip>
                    ))}
                    {channel && (
                        <Chip
                            small
                            active
                            onClick={() => set({ channel: null })}
                            data-test="inbox-channel-chip"
                        >
                            <span className="flex max-w-36 items-center gap-1.5">
                                <span className="truncate">{channel.name}</span>
                                <X aria-hidden className="size-3.5 shrink-0" />
                                <span className="sr-only">
                                    Show every channel
                                </span>
                            </span>
                        </Chip>
                    )}
                </div>
            </div>

            <AnimatePresence initial={false}>
                {ticking && (
                    <motion.div
                        key="bulk"
                        initial={{ height: 0, opacity: 0 }}
                        animate={{ height: 'auto', opacity: 1 }}
                        exit={{ height: 0, opacity: 0 }}
                        transition={ease}
                        className="overflow-hidden border-b border-white/10 bg-panel-2/70"
                    >
                        <BulkBar
                            inbox={inbox}
                            place={filters.status}
                            shown={shown}
                            members={members}
                            me={me}
                            assignAny={can.assignAny}
                            onClose={() => {
                                inbox.setPicked([]);
                                setSelecting(false);
                            }}
                        />
                    </motion.div>
                )}
            </AnimatePresence>

            <div
                className="min-h-0 flex-1 overflow-x-hidden overflow-y-auto"
                data-test="inbox-threads"
            >
                {list.threads === null && list.error === null && (
                    <div className="grid h-40 place-items-center">
                        <Spinner className="size-6 text-muted-foreground" />
                        <span className="sr-only">Loading conversations</span>
                    </div>
                )}

                {list.error !== null && (
                    <div className="grid justify-items-start gap-3 p-5">
                        <p role="alert" className="text-[15px] text-bad">
                            {list.error}
                        </p>
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            onClick={() => void inbox.retryList()}
                        >
                            Try again
                        </Button>
                    </div>
                )}

                {list.threads !== null && list.threads.length === 0 && (
                    <div className="grid justify-items-start gap-2 p-6">
                        {filtered ? (
                            <SearchX
                                aria-hidden
                                className="size-7 text-muted-foreground"
                            />
                        ) : (
                            <InboxIcon
                                aria-hidden
                                className="size-7 text-inbox"
                            />
                        )}
                        <h2 className="font-display text-xl font-extrabold tracking-[-0.02em]">
                            {filtered
                                ? 'Nothing matches'
                                : EMPTY[filters.status].title}
                        </h2>
                        <p className="text-[15px] text-muted-foreground">
                            {filtered
                                ? 'No conversation fits these filters.'
                                : EMPTY[filters.status].text}
                        </p>
                        {filtered && (
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                className="mt-1"
                                onClick={() =>
                                    setFilters({
                                        ...DEFAULT_FILTERS,
                                        status: filters.status,
                                    })
                                }
                            >
                                Clear filters
                            </Button>
                        )}
                    </div>
                )}

                {list.threads !== null && list.threads.length > 0 && (
                    <ul className="grid grid-cols-[minmax(0,1fr)]">
                        <AnimatePresence initial={false}>
                            {list.threads.map((thread) => (
                                <motion.li
                                    key={thread.id}
                                    layout="position"
                                    initial={{ opacity: 0, y: -8 }}
                                    animate={{ opacity: 1, y: 0 }}
                                    exit={{ opacity: 0, x: -16 }}
                                    transition={ease}
                                >
                                    <ThreadRow
                                        thread={thread}
                                        active={thread.id === selected}
                                        onOpen={() => inbox.select(thread.id)}
                                        tickable={canBulk}
                                        ticking={ticking}
                                        ticked={picked.includes(thread.id)}
                                        onTick={() =>
                                            inbox.togglePicked(thread.id)
                                        }
                                    />
                                </motion.li>
                            ))}
                        </AnimatePresence>
                    </ul>
                )}

                {list.threads !== null && list.next !== null && (
                    <div className="grid place-items-center p-4">
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            disabled={list.loadingMore}
                            onClick={() => void inbox.loadMore()}
                            data-test="inbox-load-more"
                        >
                            {list.loadingMore && <Spinner className="size-4" />}
                            Show more
                        </Button>
                    </div>
                )}
            </div>
        </section>
    );
}

/** What to do with the ticked conversations. Which actions make sense depends on the list they are in. */
function BulkBar({
    inbox,
    place,
    shown,
    members,
    me,
    assignAny,
    onClose,
}: {
    inbox: Inbox;
    place: ThreadPlace;
    shown: InboxThread[];
    members: InboxMember[];
    me: number;
    assignAny: boolean;
    onClose: () => void;
}) {
    const { picked, bulk, bulkBusy } = inbox;
    const none = picked.length === 0;
    const all = shown.length > 0 && picked.length >= shown.length;
    const off = none || bulkBusy;

    return (
        <div
            data-test="inbox-bulk"
            className="grid grid-cols-[minmax(0,1fr)] gap-2 px-3 py-2.5"
        >
            <div className="flex items-center gap-2.5">
                <button
                    type="button"
                    role="checkbox"
                    aria-checked={all ? true : none ? false : 'mixed'}
                    aria-label="Select every conversation shown"
                    data-test="inbox-bulk-all"
                    onClick={() =>
                        inbox.setPicked(
                            all ? [] : shown.map((thread) => thread.id),
                        )
                    }
                    className={cn(
                        'grid size-6 shrink-0 place-items-center rounded-md border outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                        none
                            ? 'border-white/30'
                            : 'border-inbox bg-inbox text-primary-foreground',
                    )}
                >
                    {all ? (
                        <Check aria-hidden className="size-4" />
                    ) : (
                        !none && (
                            <span
                                aria-hidden
                                className="h-0.5 w-3 rounded-full bg-current"
                            />
                        )
                    )}
                </button>
                <span
                    aria-live="polite"
                    className="min-w-0 flex-1 truncate text-sm font-semibold"
                >
                    {none
                        ? 'Tick the conversations to change'
                        : `${picked.length} selected`}
                </span>
                {bulkBusy && (
                    <Spinner className="size-4 text-muted-foreground" />
                )}
                <Button
                    type="button"
                    size="icon"
                    variant="ghost"
                    aria-label="Stop selecting"
                    onClick={onClose}
                    className="size-8"
                >
                    <X className="size-4" />
                </Button>
            </div>

            <div className="flex flex-wrap gap-1.5">
                {place !== 'done' && (
                    <Button
                        type="button"
                        size="sm"
                        variant="secondary"
                        disabled={off}
                        data-test="inbox-bulk-done"
                        onClick={() => void bulk('done')}
                    >
                        <Check className="size-4" />
                        Done
                    </Button>
                )}
                {place !== 'open' && (
                    <Button
                        type="button"
                        size="sm"
                        variant="secondary"
                        disabled={off}
                        data-test="inbox-bulk-open"
                        onClick={() => void bulk('open')}
                    >
                        <RotateCcw className="size-4" />
                        Open again
                    </Button>
                )}
                {place === 'open' && (
                    <SnoozeMenu
                        align="start"
                        disabled={off}
                        onSnooze={(until) =>
                            void bulk('snooze', { snoozed_until: until })
                        }
                    >
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            disabled={off}
                            data-test="inbox-bulk-snooze"
                        >
                            <AlarmClock className="size-4" />
                            Snooze
                        </Button>
                    </SnoozeMenu>
                )}
                <DropdownMenu>
                    <DropdownMenuTrigger asChild disabled={off}>
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            disabled={off}
                            data-test="inbox-bulk-assign"
                        >
                            <UserRound className="size-4" />
                            Assign
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        align="start"
                        className="max-h-80 w-60 overflow-y-auto rounded-2xl border-white/10 bg-panel-2 p-1.5"
                    >
                        <DropdownMenuItem
                            onSelect={() =>
                                void bulk('assign', { assignee_id: me })
                            }
                            className="rounded-xl px-3 py-2.5 text-[15px]"
                        >
                            Assign to me
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            onSelect={() =>
                                void bulk('assign', { assignee_id: null })
                            }
                            className="rounded-xl px-3 py-2.5 text-[15px]"
                        >
                            Unassign
                        </DropdownMenuItem>
                        {assignAny && members.length > 1 && (
                            <>
                                <DropdownMenuSeparator className="bg-white/10" />
                                {members
                                    .filter((member) => member.id !== me)
                                    .map((member) => (
                                        <DropdownMenuItem
                                            key={member.id}
                                            onSelect={() =>
                                                void bulk('assign', {
                                                    assignee_id: member.id,
                                                })
                                            }
                                            className="rounded-xl px-3 py-2.5 text-[15px]"
                                        >
                                            <span className="truncate">
                                                {member.name}
                                            </span>
                                        </DropdownMenuItem>
                                    ))}
                            </>
                        )}
                    </DropdownMenuContent>
                </DropdownMenu>
                {place === 'open' && (
                    <Button
                        type="button"
                        size="sm"
                        variant="secondary"
                        disabled={off}
                        data-test="inbox-bulk-read"
                        onClick={() => void bulk('read')}
                    >
                        <MailOpen className="size-4" />
                        Read
                    </Button>
                )}
            </div>
        </div>
    );
}

function ThreadRow({
    thread,
    active,
    onOpen,
    tickable,
    ticking,
    ticked,
    onTick,
}: {
    thread: InboxThread;
    active: boolean;
    onOpen: () => void;
    /** The viewer may change conversations, so a row can be ticked. */
    tickable: boolean;
    /** Ticking is going on: every row shows its box. */
    ticking: boolean;
    ticked: boolean;
    onTick: () => void;
}) {
    const name = personName(thread.participant);

    return (
        <div className="group relative">
            <button
                type="button"
                onClick={onOpen}
                aria-current={active ? 'true' : undefined}
                data-test="inbox-thread"
                data-thread={thread.id}
                className={cn(
                    'relative flex w-full items-start gap-3 border-b border-white/5 px-4 py-3.5 text-left transition-colors outline-none focus-visible:bg-white/8',
                    active || ticked ? 'bg-white/8' : 'hover:bg-white/4',
                )}
            >
                {active && (
                    <motion.span
                        layoutId="inbox-active"
                        transition={spring}
                        className="absolute inset-y-2 left-0 w-1 rounded-r-full bg-inbox"
                    />
                )}
                <PersonAvatar
                    name={name}
                    src={thread.participant.avatar_url}
                    platform={thread.platform}
                />
                <span className="grid min-w-0 flex-1 grid-cols-[minmax(0,1fr)] gap-0.5">
                    <span className="flex items-baseline gap-2">
                        <span
                            className={cn(
                                'truncate text-[15px]',
                                thread.unread
                                    ? 'font-bold text-foreground'
                                    : 'font-semibold text-foreground/90',
                            )}
                        >
                            {name}
                        </span>
                        <time
                            dateTime={thread.last_message_at}
                            className="ml-auto shrink-0 font-mono text-xs text-muted-foreground"
                        >
                            {shortAgo(thread.last_message_at)}
                        </time>
                    </span>
                    <span className="flex min-w-0 items-center gap-2">
                        <KindLabel kind={thread.kind} />
                        {thread.rating !== null && (
                            <Stars rating={thread.rating} />
                        )}
                        <span className="truncate text-xs text-muted-foreground">
                            {thread.channel.name}
                        </span>
                    </span>
                    <span
                        className={cn(
                            'line-clamp-2 text-sm',
                            thread.unread
                                ? 'text-foreground'
                                : 'text-muted-foreground',
                        )}
                    >
                        {thread.last_message_preview ?? 'No text'}
                    </span>
                    {(thread.snoozed_until !== null ||
                        thread.back_from_snooze) && (
                        <span
                            data-test="inbox-thread-snooze"
                            className={cn(
                                'mt-0.5 inline-flex items-center gap-1.5 text-xs font-semibold',
                                thread.back_from_snooze
                                    ? 'text-inbox'
                                    : 'text-muted-foreground',
                            )}
                        >
                            <AlarmClock aria-hidden className="size-3.5" />
                            {thread.snoozed_until !== null
                                ? `Back ${snoozeTime(thread.snoozed_until)}`
                                : 'Back from snooze'}
                        </span>
                    )}
                </span>
                <span className="flex shrink-0 flex-col items-end gap-2 pt-1">
                    {thread.unread && (
                        <span className="size-2.5 rounded-full bg-inbox">
                            <span className="sr-only">Unread</span>
                        </span>
                    )}
                    {thread.assignee && (
                        <span
                            title={`Assigned to ${thread.assignee.name}`}
                            className="grid size-6 place-items-center rounded-full bg-white/10 font-mono text-[10px] text-muted-foreground"
                        >
                            <span aria-hidden>
                                {initialsOf(thread.assignee.name)}
                            </span>
                            <span className="sr-only">
                                Assigned to {thread.assignee.name}
                            </span>
                        </span>
                    )}
                </span>
            </button>

            {/* Over the picture, and beside the row's own button: a button inside a button is not allowed. */}
            {tickable && (
                <button
                    type="button"
                    role="checkbox"
                    aria-checked={ticked}
                    aria-label={`Select the conversation with ${name}`}
                    data-test="inbox-thread-tick"
                    onClick={onTick}
                    className={cn(
                        'absolute top-3.5 left-4 grid size-11 place-items-center rounded-full border transition-opacity outline-none focus-visible:opacity-100 focus-visible:ring-2 focus-visible:ring-foreground',
                        ticked
                            ? 'border-inbox bg-inbox text-primary-foreground opacity-100'
                            : 'border-white/25 bg-panel-2/95 text-transparent',
                        !ticked &&
                            (ticking
                                ? 'opacity-100'
                                : 'opacity-0 group-hover:opacity-100'),
                    )}
                >
                    <Check aria-hidden className="size-5" />
                </button>
            )}
        </div>
    );
}
