import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, GripVertical, Plus } from 'lucide-react';
import { AnimatePresence, LayoutGroup, motion } from 'motion/react';
import { useState } from 'react';
import type { DragEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { PlanRow } from '@/features/plan/plan-row';
import type { PostActions } from '@/features/posts/post-actions';
import { PostArt, RepeatMark } from '@/features/posts/post-bits';
import { postLabel, postTone } from '@/features/posts/status';
import { excerpt } from '@/features/posts/text';
import {
    addDays,
    addMonths,
    dayMonth,
    dayNumber,
    dayRange,
    fullDay,
    monthGrid,
    monthYear,
    relativeDay,
    startOfMonth,
    weekOf,
    weekdayShort,
} from '@/features/posts/time';
import { ease, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { create as newPost, edit as editPost } from '@/routes/posts';
import type { CalendarPost } from '@/types';

export type CalendarMode = 'month' | 'week';

/** The first and last day a calendar view shows. */
export function calendarRange(
    mode: CalendarMode,
    anchor: string,
): { from: string; to: string; days: string[] } {
    const days = mode === 'month' ? monthGrid(anchor) : weekOf(anchor);

    return { from: days[0], to: days[days.length - 1], days };
}

type Props = {
    mode: CalendarMode;
    /** Any day inside the month or week on screen. */
    anchor: string;
    today: string;
    workspace: string;
    timezone: string;
    posts: CalendarPost[];
    loading: boolean;
    error: string | null;
    truncated: boolean;
    /** Whether the member may write posts. */
    canWrite: boolean;
    actions: PostActions;
    onAnchor: (day: string) => void;
    onMode: (mode: CalendarMode) => void;
    onRetry: () => void;
};

const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

/**
 * Plan as a calendar: a month grid or one week. Posts are chips with
 * their status; a scheduled post can be dragged to another day, and every
 * post of the picked day is listed below with all its actions.
 */
export function PlanCalendar({
    mode,
    anchor,
    today,
    workspace,
    timezone,
    posts,
    loading,
    error,
    truncated,
    canWrite,
    actions,
    onAnchor,
    onMode,
    onRetry,
}: Props) {
    const { days, from } = calendarRange(mode, anchor);
    const [picked, setPicked] = useState<string | null>(null);
    const [dragging, setDragging] = useState<string | null>(null);
    const [over, setOver] = useState<string | null>(null);
    const [direction, setDirection] = useState(1);

    const selected = picked !== null && days.includes(picked) ? picked : null;
    const byDay = new Map<string, CalendarPost[]>();

    for (const post of posts) {
        if (post.local_date) {
            byDay.set(post.local_date, [
                ...(byDay.get(post.local_date) ?? []),
                post,
            ]);
        }
    }

    const step = (amount: number) => {
        setDirection(amount);
        onAnchor(
            mode === 'month'
                ? addMonths(startOfMonth(anchor), amount)
                : addDays(anchor, amount * 7),
        );
    };

    const dragged = posts.find((post) => post.id === dragging) ?? null;
    const canDropOn = (day: string) =>
        dragged !== null && day >= today && day !== dragged.local_date;

    const dropHandlers = (day: string) => ({
        onDragOver: (event: DragEvent) => {
            if (canDropOn(day)) {
                event.preventDefault();
                event.dataTransfer.dropEffect = 'move';
                setOver(day);
            }
        },
        onDragLeave: () =>
            setOver((current) => (current === day ? null : current)),
        onDrop: (event: DragEvent) => {
            event.preventDefault();

            if (dragged && canDropOn(day)) {
                actions.moveToDay(dragged, day);
            }

            setDragging(null);
            setOver(null);
        },
    });

    const title =
        mode === 'month' ? monthYear(anchor) : dayRange(days[0], days[6]);

    return (
        <div className="grid gap-4" data-test="plan-calendar">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2.5">
                <h2
                    aria-live="polite"
                    data-test="calendar-title"
                    className="mr-auto font-display text-[clamp(1.5rem,3.4vw,2rem)] leading-none font-extrabold tracking-[-0.03em]"
                >
                    {title}
                </h2>
                {loading && (
                    <Spinner className="size-4 text-muted-foreground" />
                )}
                <div
                    role="group"
                    aria-label="Calendar range"
                    className="inline-flex rounded-full bg-panel-2 p-1"
                >
                    {(['month', 'week'] as const).map((value) => (
                        <button
                            key={value}
                            type="button"
                            aria-pressed={mode === value}
                            data-test={`calendar-mode-${value}`}
                            onClick={() => onMode(value)}
                            className={cn(
                                'relative h-9 rounded-full px-4 text-sm font-semibold capitalize outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                mode === value
                                    ? 'text-foreground'
                                    : 'text-muted-foreground hover:text-foreground',
                            )}
                        >
                            {mode === value && (
                                <motion.span
                                    layoutId="calendar-mode"
                                    transition={spring}
                                    className="absolute inset-0 rounded-full bg-[#33363f]"
                                />
                            )}
                            <span className="relative">{value}</span>
                        </button>
                    ))}
                </div>
                <div className="flex items-center gap-1.5">
                    <Button
                        size="icon"
                        variant="secondary"
                        aria-label={
                            mode === 'month'
                                ? 'Previous month'
                                : 'Previous week'
                        }
                        data-test="calendar-prev"
                        onClick={() => step(-1)}
                    >
                        <ChevronLeft />
                    </Button>
                    <Button
                        size="sm"
                        variant="secondary"
                        data-test="calendar-today"
                        onClick={() => {
                            setDirection(today > anchor ? 1 : -1);
                            onAnchor(today);
                            setPicked(today);
                        }}
                    >
                        Today
                    </Button>
                    <Button
                        size="icon"
                        variant="secondary"
                        aria-label={
                            mode === 'month' ? 'Next month' : 'Next week'
                        }
                        data-test="calendar-next"
                        onClick={() => step(1)}
                    >
                        <ChevronRight />
                    </Button>
                </div>
            </div>

            {error && (
                <div
                    role="alert"
                    className="flex flex-wrap items-center gap-3 rounded-[20px] border border-bad/40 bg-bad/10 px-4 py-3 text-[15px] font-medium text-bad"
                >
                    <span className="min-w-0 flex-1 basis-52">{error}</span>
                    <Button size="sm" variant="secondary" onClick={onRetry}>
                        Try again
                    </Button>
                </div>
            )}

            {truncated && (
                <p className="rounded-2xl border border-warn/40 bg-warn/10 px-4 py-3 text-sm font-medium text-warn">
                    This range has more than 1,000 posts. Only the first 1,000
                    are shown; narrow the filters to see the rest.
                </p>
            )}

            <div className="overflow-hidden rounded-[22px] border border-white/10 bg-panel/85 p-2 backdrop-blur-xl sm:p-3">
                {mode === 'month' && (
                    <div
                        aria-hidden
                        className="mb-1.5 grid grid-cols-7 gap-1 px-1 text-center text-[11px] font-semibold tracking-[0.06em] text-muted-foreground uppercase sm:gap-1.5"
                    >
                        {WEEKDAYS.map((name) => (
                            <span key={name}>{name}</span>
                        ))}
                    </div>
                )}

                <LayoutGroup>
                    <AnimatePresence
                        mode="wait"
                        initial={false}
                        custom={direction}
                    >
                        <motion.div
                            key={`${mode}-${from}`}
                            custom={direction}
                            initial="enter"
                            animate="center"
                            exit="leave"
                            variants={{
                                enter: (way: number) => ({
                                    opacity: 0,
                                    x: way * 24,
                                }),
                                center: { opacity: 1, x: 0, transition: ease },
                                leave: (way: number) => ({
                                    opacity: 0,
                                    x: way * -24,
                                    transition: { duration: 0.12 },
                                }),
                            }}
                            className={cn(
                                'grid gap-1 sm:gap-1.5',
                                mode === 'month'
                                    ? 'grid-cols-7'
                                    : 'grid-cols-1 md:grid-cols-7',
                            )}
                        >
                            {days.map((day) => {
                                const list = byDay.get(day) ?? [];
                                const outside =
                                    mode === 'month' &&
                                    day.slice(0, 7) !== anchor.slice(0, 7);
                                const past = day < today;
                                const limit =
                                    mode === 'month' ? 3 : list.length;
                                const label = `${fullDay(day)}, ${list.length === 0 ? 'no posts' : list.length === 1 ? '1 post' : `${list.length} posts`}`;

                                return (
                                    <div
                                        key={day}
                                        data-test="calendar-day"
                                        data-day={day}
                                        {...dropHandlers(day)}
                                        className={cn(
                                            'group/day relative flex min-w-0 flex-col gap-1 rounded-[14px] bg-panel-2 p-1.5 transition-colors',
                                            mode === 'month'
                                                ? 'min-h-[60px] md:min-h-[124px]'
                                                : 'min-h-[76px] md:min-h-[340px]',
                                            outside && 'bg-panel-2/40',
                                            selected === day &&
                                                'ring-2 ring-foreground/70',
                                            over === day &&
                                                'bg-plan/20 ring-2 ring-plan',
                                            dragging &&
                                                !canDropOn(day) &&
                                                'opacity-50',
                                        )}
                                    >
                                        <button
                                            type="button"
                                            aria-label={label}
                                            aria-pressed={selected === day}
                                            onClick={() => setPicked(day)}
                                            className="absolute inset-0 rounded-[14px] outline-none focus-visible:ring-2 focus-visible:ring-foreground"
                                        />
                                        <div className="pointer-events-none relative flex items-center justify-between gap-1 px-0.5">
                                            <span
                                                className={cn(
                                                    'flex items-center gap-1.5 text-xs font-semibold',
                                                    day === today
                                                        ? 'text-plan'
                                                        : outside || past
                                                          ? 'text-muted-foreground/60'
                                                          : 'text-muted-foreground',
                                                )}
                                            >
                                                {mode === 'week' && (
                                                    <span>
                                                        {weekdayShort(day)}
                                                    </span>
                                                )}
                                                <span
                                                    className={cn(
                                                        'grid min-w-6 place-items-center rounded-full font-mono',
                                                        day === today &&
                                                            'h-6 bg-plan px-1.5 text-primary-foreground',
                                                    )}
                                                >
                                                    {dayNumber(day)}
                                                </span>
                                                {day === today && (
                                                    <span className="sr-only">
                                                        Today
                                                    </span>
                                                )}
                                            </span>
                                            {canWrite && !past && (
                                                <Link
                                                    href={
                                                        newPost({
                                                            query: {
                                                                date: day,
                                                            },
                                                        }).url
                                                    }
                                                    data-test="calendar-add"
                                                    aria-label={`New post on ${fullDay(day)}`}
                                                    className={cn(
                                                        'pointer-events-auto hidden size-7 place-items-center rounded-full bg-white/10 text-foreground opacity-0 transition-opacity outline-none group-hover/day:opacity-100 hover:bg-plan hover:text-primary-foreground focus-visible:opacity-100 focus-visible:ring-2 focus-visible:ring-foreground md:grid',
                                                        mode === 'week' &&
                                                            'grid opacity-100',
                                                    )}
                                                >
                                                    <Plus className="size-4" />
                                                </Link>
                                            )}
                                        </div>

                                        {/* Phones in month view: how many, not which. */}
                                        {mode === 'month' &&
                                            list.length > 0 && (
                                                <span
                                                    aria-hidden
                                                    className="pointer-events-none relative mt-auto flex flex-wrap items-center justify-center gap-0.5 pb-0.5 md:hidden"
                                                >
                                                    {list
                                                        .slice(0, 4)
                                                        .map((post) => (
                                                            <span
                                                                key={post.id}
                                                                className="size-1.5 rounded-full"
                                                                style={{
                                                                    background:
                                                                        postTone(
                                                                            post,
                                                                        ).color,
                                                                }}
                                                            />
                                                        ))}
                                                    {list.length > 4 && (
                                                        <span className="font-mono text-[9px] text-muted-foreground">
                                                            +{list.length - 4}
                                                        </span>
                                                    )}
                                                </span>
                                            )}

                                        <ul
                                            className={cn(
                                                'relative grid min-w-0 gap-1',
                                                mode === 'month' &&
                                                    'hidden md:grid',
                                            )}
                                        >
                                            {list
                                                .slice(0, limit)
                                                .map((post) => (
                                                    <CalendarChip
                                                        key={post.id}
                                                        post={post}
                                                        workspace={workspace}
                                                        detailed={
                                                            mode === 'week'
                                                        }
                                                        busy={
                                                            actions.busy ===
                                                            post.id
                                                        }
                                                        lifted={
                                                            dragging === post.id
                                                        }
                                                        onDragStart={() =>
                                                            setDragging(post.id)
                                                        }
                                                        onDragEnd={() => {
                                                            setDragging(null);
                                                            setOver(null);
                                                        }}
                                                    />
                                                ))}
                                        </ul>
                                        {list.length > limit && (
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    onMode('week');
                                                    onAnchor(day);
                                                    setPicked(day);
                                                }}
                                                className="relative hidden h-6 rounded-full px-2 text-left text-xs font-semibold text-muted-foreground outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground md:block"
                                            >
                                                +{list.length - limit} more
                                            </button>
                                        )}
                                    </div>
                                );
                            })}
                        </motion.div>
                    </AnimatePresence>
                </LayoutGroup>
            </div>

            <p className="text-[13px] text-muted-foreground">
                Pick a day to see its posts and every action for them. On a
                larger screen, drag a scheduled post to another day to move it;
                it keeps its time of day.
            </p>

            <AnimatePresence initial={false} mode="popLayout">
                {selected && (
                    <motion.section
                        key={selected}
                        initial={{ opacity: 0, y: 10 }}
                        animate={{ opacity: 1, y: 0, transition: ease }}
                        exit={{ opacity: 0, transition: { duration: 0.1 } }}
                        aria-labelledby="calendar-day-heading"
                        data-test="calendar-day-panel"
                        className="grid gap-3"
                    >
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                            <h3
                                id="calendar-day-heading"
                                className="mr-auto font-display text-[22px] font-extrabold tracking-[-0.02em]"
                            >
                                {relativeDay(selected, today) && (
                                    <span className="text-plan">
                                        {relativeDay(selected, today)}{' '}
                                    </span>
                                )}
                                {weekdayShort(selected)} {dayMonth(selected)}
                            </h3>
                            {canWrite && selected >= today && (
                                <Button asChild size="sm">
                                    <Link
                                        href={
                                            newPost({
                                                query: { date: selected },
                                            }).url
                                        }
                                        data-test="calendar-day-new"
                                    >
                                        <Plus />
                                        New post on this day
                                    </Link>
                                </Button>
                            )}
                        </div>
                        {(byDay.get(selected) ?? []).length === 0 ? (
                            <p className="rounded-[20px] border border-dashed border-white/15 px-4 py-6 text-center text-[15px] text-muted-foreground">
                                Nothing planned for this day.
                            </p>
                        ) : (
                            <ul className="grid gap-2.5">
                                <AnimatePresence initial={false}>
                                    {(byDay.get(selected) ?? []).map((post) => (
                                        <PlanRow
                                            key={post.id}
                                            post={post}
                                            workspace={workspace}
                                            timezone={timezone}
                                            actions={actions}
                                        />
                                    ))}
                                </AnimatePresence>
                            </ul>
                        )}
                    </motion.section>
                )}
            </AnimatePresence>
        </div>
    );
}

type ChipProps = {
    post: CalendarPost;
    workspace: string;
    /** Week view: picture and two lines. */
    detailed: boolean;
    busy: boolean;
    lifted: boolean;
    onDragStart: () => void;
    onDragEnd: () => void;
};

/** A post on the calendar: time, status icon and first words. Drag it when it can be moved. */
function CalendarChip({
    post,
    workspace: _workspace,
    detailed,
    busy,
    lifted,
    onDragStart,
    onDragEnd,
}: ChipProps) {
    const tone = postTone(post);
    const Icon = tone.icon;
    const movable = post.can.reschedule;
    const text = excerpt(post.text, 80) || 'No text';

    return (
        <motion.li
            layout
            layoutId={`calendar-chip-${post.id}`}
            transition={spring}
            animate={{ scale: lifted ? 1.03 : 1, opacity: busy ? 0.5 : 1 }}
            className="min-w-0"
        >
            <Link
                href={editPost({ post: post.id }).url}
                draggable={movable}
                data-test="calendar-chip"
                data-post={post.id}
                data-status={post.status}
                data-movable={movable}
                title={`${post.local_time ?? ''} ${postLabel(post)}: ${text}`}
                onDragStart={(event) => {
                    if (!movable) {
                        event.preventDefault();

                        return;
                    }

                    event.dataTransfer.effectAllowed = 'move';
                    event.dataTransfer.setData('text/plain', post.id);
                    onDragStart();
                }}
                onDragEnd={onDragEnd}
                className={cn(
                    'flex min-w-0 items-center gap-1.5 rounded-[10px] border-l-[3px] bg-[#15161b] py-1 pr-1.5 pl-1.5 text-xs outline-none hover:bg-[#2a2c34] focus-visible:ring-2 focus-visible:ring-foreground',
                    movable && 'cursor-grab active:cursor-grabbing',
                    lifted && 'shadow-[0_12px_30px_rgb(0_0_0/0.5)]',
                    detailed && 'items-start gap-2 py-1.5',
                )}
                style={{ borderLeftColor: tone.color }}
            >
                {detailed && (
                    <PostArt post={post} className="h-10 w-8 rounded-md" />
                )}
                <span className="min-w-0 flex-1">
                    <span className="flex items-center gap-1">
                        <Icon
                            className={cn(
                                'size-3 shrink-0',
                                tone.spin && 'motion-safe:animate-spin',
                            )}
                            style={{ color: tone.color }}
                        />
                        <span className="font-mono font-medium">
                            {post.local_time}
                        </span>
                        <RepeatMark series={post.series} />
                        <span className="sr-only">{postLabel(post)}:</span>
                        {!detailed && (
                            <span className="truncate text-muted-foreground">
                                {text}
                            </span>
                        )}
                        {detailed && (
                            <span
                                className="truncate font-semibold"
                                style={{ color: tone.color }}
                            >
                                {postLabel(post)}
                            </span>
                        )}
                    </span>
                    {detailed && (
                        <span className="mt-0.5 line-clamp-2 text-muted-foreground">
                            {text}
                        </span>
                    )}
                </span>
                {movable && (
                    <GripVertical
                        aria-hidden
                        className="hidden size-3 shrink-0 text-muted-foreground/60 md:block"
                    />
                )}
            </Link>
        </motion.li>
    );
}
