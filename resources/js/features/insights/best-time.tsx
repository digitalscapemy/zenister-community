import { CalendarClock } from 'lucide-react';
import { motion } from 'motion/react';
import { useMemo, useState } from 'react';
import type { KeyboardEvent, PointerEvent } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { EmptyState } from '@/components/zen/empty-state';
import { Panel } from '@/components/zen/panel';
import { platformName } from '@/components/zen/platform-icon';
import { errorMessage, request } from '@/features/posts/api';
import { timezoneLabel } from '@/features/posts/time';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { slots as slotsRoute } from '@/routes/insights';
import {
    WEEKDAYS,
    dayLabel,
    exact,
    hourLabel,
    times,
    weekdayName,
} from './format';
import { useWidth } from './trend-chart';
import type { BestTime, BestTimeCell, InsightsChannel } from './types';

type Props = {
    bestTime: BestTime;
    channels: InsightsChannel[];
    /** The channel the screen is filtered to, if any. */
    chosen: InsightsChannel | null;
    timezone: string;
    workspace: string;
    /** May change a channel's queue slots. */
    canConfigure: boolean;
};

const LEFT = 44;
const TOP = 22;
const ROW = 30;
const GAP = 2;
const HOURS = Array.from({ length: 24 }, (_, hour) => hour);

const keyOf = (weekday: number, hour: number) => weekday * 100 + hour;

const postsLabel = (count: number) =>
    count === 1 ? '1 post' : `${exact(count)} posts`;

/** Why there is no heatmap, in the workspace's own numbers. */
function shortfall(bestTime: BestTime): string {
    const days = `${dayLabel(bestTime.window.from)} and ${dayLabel(bestTime.window.to)}`;
    const needed = bestTime.minimum.posts;

    switch (bestTime.reason) {
        case 'no_posts':
            return `Nothing was published between ${days}. A best time is worked out from at least ${needed} of your own published posts.`;
        case 'no_numbers':
            return `${postsLabel(bestTime.posts)} went out between ${days}, but none has an engagement number yet. They are read with the next sync.`;
        case 'no_engagement':
            return `The posts published between ${days} got no engagement to compare, so no weekday or hour stands out.`;
        default:
            return `${postsLabel(bestTime.measured)} published between ${days} ${bestTime.measured === 1 ? 'has' : 'have'} an engagement number. It takes at least ${needed} before a weekday and hour can honestly be called better than another.`;
    }
}

function Heatmap({
    bestTime,
    timezone,
}: {
    bestTime: BestTime;
    timezone: string;
}) {
    const [ref, width] = useWidth();
    const [active, setActive] = useState<{
        weekday: number;
        hour: number;
    } | null>(null);

    const cells = useMemo(
        () =>
            new Map(
                bestTime.cells.map((cell) => [
                    keyOf(cell.weekday, cell.hour),
                    cell,
                ]),
            ),
        [bestTime.cells],
    );
    const rank = useMemo(
        () =>
            new Map(
                bestTime.top.map((cell, index) => [
                    keyOf(cell.weekday, cell.hour),
                    index + 1,
                ]),
            ),
        [bestTime.top],
    );

    const ranked = bestTime.cells.filter((cell) => cell.enough);
    const low = Math.min(...ranked.map((cell) => cell.score));
    const high = Math.max(...ranked.map((cell) => cell.score));
    const strength = (score: number) =>
        high > low ? (score - low) / (high - low) : 1;

    const column = (width - LEFT) / 24;
    const height = TOP + ROW * 7;
    const x = (hour: number) => LEFT + hour * column;
    const y = (weekday: number) => TOP + (weekday - 1) * ROW;

    const pick = (event: PointerEvent<SVGSVGElement>) => {
        const box = event.currentTarget.getBoundingClientRect();
        const hour = Math.floor((event.clientX - box.left - LEFT) / column);
        const weekday = Math.floor((event.clientY - box.top - TOP) / ROW) + 1;

        setActive(
            hour >= 0 && hour < 24 && weekday >= 1 && weekday <= 7
                ? { weekday, hour }
                : null,
        );
    };

    const onKey = (event: KeyboardEvent<SVGSVGElement>) => {
        const move: Record<string, [number, number]> = {
            ArrowLeft: [0, -1],
            ArrowRight: [0, 1],
            ArrowUp: [-1, 0],
            ArrowDown: [1, 0],
        };
        const step = move[event.key];

        if (!step) {
            return;
        }

        event.preventDefault();

        setActive((current) => {
            const from = current ?? bestTime.top[0] ?? { weekday: 1, hour: 9 };

            return {
                weekday: Math.max(1, Math.min(7, from.weekday + step[0])),
                hour: Math.max(0, Math.min(23, from.hour + step[1])),
            };
        });
    };

    const cell = active ? cells.get(keyOf(active.weekday, active.hour)) : null;
    const position = active ? rank.get(keyOf(active.weekday, active.hour)) : 0;

    return (
        <div ref={ref} className="relative">
            <svg
                role="img"
                tabIndex={0}
                aria-label={`Engagement by weekday and hour, ${timezoneLabel(timezone, new Date())}. Use the arrow keys to read each hour.`}
                width={width}
                height={height}
                viewBox={`0 0 ${width} ${height}`}
                className="block touch-pan-y rounded-lg outline-none focus-visible:ring-2 focus-visible:ring-foreground/70"
                onPointerMove={pick}
                onPointerDown={pick}
                onPointerLeave={() => setActive(null)}
                onBlur={() => setActive(null)}
                onKeyDown={onKey}
                data-test="best-time-heatmap"
            >
                {HOURS.filter((hour) => hour % 3 === 0).map((hour) => (
                    <text
                        key={hour}
                        x={x(hour) + column / 2}
                        y={13}
                        textAnchor="middle"
                        className="fill-muted-foreground font-mono text-[11px]"
                    >
                        {String(hour).padStart(2, '0')}
                    </text>
                ))}

                {WEEKDAYS.map((name, index) => (
                    <text
                        key={name}
                        x={0}
                        y={y(index + 1) + ROW / 2 + 4}
                        className="fill-muted-foreground font-mono text-[11px]"
                    >
                        {name.slice(0, 3)}
                    </text>
                ))}

                {WEEKDAYS.map((_, index) =>
                    HOURS.map((hour) => {
                        const weekday = index + 1;
                        const item = cells.get(keyOf(weekday, hour));
                        const place = rank.get(keyOf(weekday, hour));
                        const box = {
                            x: x(hour) + GAP / 2,
                            y: y(weekday) + GAP / 2,
                            width: Math.max(2, column - GAP),
                            height: ROW - GAP,
                            rx: 4,
                        };

                        if (!item) {
                            return (
                                <rect
                                    key={keyOf(weekday, hour)}
                                    {...box}
                                    fill="rgb(255 255 255 / 0.035)"
                                />
                            );
                        }

                        if (!item.enough) {
                            // Posts, but too few to say anything: outlined, never coloured.
                            return (
                                <rect
                                    key={keyOf(weekday, hour)}
                                    {...box}
                                    fill="rgb(255 255 255 / 0.06)"
                                    stroke="rgb(255 255 255 / 0.38)"
                                    strokeDasharray="3 3"
                                />
                            );
                        }

                        return (
                            <g key={keyOf(weekday, hour)}>
                                <motion.rect
                                    {...box}
                                    fill="var(--color-insights)"
                                    initial={{ fillOpacity: 0 }}
                                    animate={{
                                        fillOpacity:
                                            0.16 + 0.84 * strength(item.score),
                                    }}
                                    transition={ease}
                                    stroke={place ? '#fff' : 'none'}
                                    strokeWidth={place ? 1.5 : 0}
                                />
                                {place && column >= 15 && (
                                    <text
                                        x={x(hour) + column / 2}
                                        y={y(weekday) + ROW / 2 + 4}
                                        textAnchor="middle"
                                        className="pointer-events-none fill-[#111] font-mono text-[11px] font-bold"
                                    >
                                        {place}
                                    </text>
                                )}
                            </g>
                        );
                    }),
                )}

                {active && (
                    <rect
                        x={x(active.hour) + GAP / 2 - 1.5}
                        y={y(active.weekday) + GAP / 2 - 1.5}
                        width={Math.max(2, column - GAP) + 3}
                        height={ROW - GAP + 3}
                        rx={5}
                        fill="none"
                        stroke="rgb(255 255 255 / 0.85)"
                        strokeWidth={1.5}
                        pointerEvents="none"
                    />
                )}
            </svg>

            {active && (
                <div
                    role="status"
                    className="pointer-events-none absolute z-10 max-w-64 min-w-44 rounded-xl border border-white/10 bg-popover px-3 py-2 shadow-xl"
                    style={{
                        top:
                            active.weekday > 4
                                ? y(active.weekday) - 84
                                : y(active.weekday) + ROW + 6,
                        ...(active.hour > 11
                            ? { right: width - x(active.hour) }
                            : { left: x(active.hour) + column }),
                    }}
                >
                    <p className="font-mono text-xs text-muted-foreground">
                        {weekdayName(active.weekday)} {hourLabel(active.hour)}
                    </p>
                    {cell ? (
                        <>
                            <p className="mt-1 font-display text-xl leading-none font-extrabold">
                                {cell.enough
                                    ? `${times(cell.score)} the usual post`
                                    : 'Too few posts to tell'}
                            </p>
                            <p className="mt-1 text-xs text-muted-foreground">
                                {postsLabel(cell.posts)} ·{' '}
                                {exact(Math.round(cell.engagement))} engagement
                                on average
                                {position ? ` · best time ${position}` : ''}
                            </p>
                        </>
                    ) : (
                        <p className="mt-1 text-sm text-muted-foreground">
                            Nothing was published in this hour.
                        </p>
                    )}
                </div>
            )}

            {/* A table is never smaller than its rows, so the hidden box is a div around it. */}
            <div className="sr-only">
                <table>
                    <caption>
                        Engagement by weekday and hour, for the hours that had
                        posts
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">Weekday and hour</th>
                            <th scope="col">Posts</th>
                            <th scope="col">Average engagement</th>
                            <th scope="col">Against the usual post</th>
                        </tr>
                    </thead>
                    <tbody>
                        {bestTime.cells.map((item) => (
                            <tr key={keyOf(item.weekday, item.hour)}>
                                <th scope="row">
                                    {weekdayName(item.weekday)}{' '}
                                    {hourLabel(item.hour)}
                                </th>
                                <td>{item.posts}</td>
                                <td>{item.engagement}</td>
                                <td>
                                    {item.enough
                                        ? times(item.score)
                                        : 'Too few posts to tell'}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}

/** "Use these times as queue slots": pick the channel and the times. */
function SlotsDialog({
    open,
    onOpenChange,
    top,
    channels,
    chosen,
    workspace: _workspace,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    top: BestTimeCell[];
    channels: InsightsChannel[];
    chosen: InsightsChannel | null;
    workspace: string;
}) {
    const connected = channels.filter((channel) => channel.connected);
    const [channelId, setChannelId] = useState(
        (chosen?.connected ? chosen.id : connected[0]?.id) ?? '',
    );
    const [picked, setPicked] = useState(
        () => new Set(top.map((cell) => keyOf(cell.weekday, cell.hour))),
    );
    const [replace, setReplace] = useState(false);
    const [saving, setSaving] = useState(false);

    const target = connected.find((channel) => channel.id === channelId);
    const cells = top.filter((cell) =>
        picked.has(keyOf(cell.weekday, cell.hour)),
    );

    const save = () => {
        if (!target || cells.length === 0 || saving) {
            return;
        }

        setSaving(true);

        request<{ added: number; already: number }>(slotsRoute(), {
            channel: target.id,
            source: chosen?.id ?? null,
            cells: cells.map(({ weekday, hour }) => ({ weekday, hour })),
            replace,
        })
            .then(({ added, already }) => {
                toast.success(
                    replace
                        ? `${target.name}'s queue now has ${added === 1 ? 'this 1 slot' : `these ${added} slots`}.`
                        : added === 0
                          ? `${target.name}'s queue already had ${already === 1 ? 'this slot' : 'these slots'}.`
                          : `Added ${added === 1 ? '1 slot' : `${added} slots`} to ${target.name}'s queue.`,
                );
                onOpenChange(false);
            })
            .catch((error: unknown) => toast.error(errorMessage(error)))
            .finally(() => setSaving(false));
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent data-test="best-time-slots-dialog">
                <DialogHeader>
                    <DialogTitle>Use these times as queue slots</DialogTitle>
                    <DialogDescription>
                        Each time becomes a weekly slot on the hour. Posts added
                        to the channel's queue take the next free slot; posts
                        already scheduled keep their time.
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-2">
                    <span
                        id="best-time-channel"
                        className="text-sm font-semibold"
                    >
                        Channel
                    </span>
                    <Select value={channelId} onValueChange={setChannelId}>
                        <SelectTrigger
                            aria-labelledby="best-time-channel"
                            className="h-11 w-full"
                        >
                            <SelectValue placeholder="Pick a channel" />
                        </SelectTrigger>
                        <SelectContent>
                            {connected.map((channel) => (
                                <SelectItem key={channel.id} value={channel.id}>
                                    {channel.name} ·{' '}
                                    {platformName(channel.platform)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    {chosen === null && connected.length > 1 && (
                        <p className="text-xs text-muted-foreground">
                            These times come from all channels together. Filter
                            the screen to one channel to see its own.
                        </p>
                    )}
                </div>

                <fieldset className="grid gap-1">
                    <legend className="mb-1 text-sm font-semibold">
                        Times
                    </legend>
                    {top.map((cell) => {
                        const key = keyOf(cell.weekday, cell.hour);

                        return (
                            <label
                                key={key}
                                className="flex min-h-11 cursor-pointer items-center gap-3 rounded-xl px-2 hover:bg-white/[0.04]"
                            >
                                <Checkbox
                                    checked={picked.has(key)}
                                    onCheckedChange={(checked) =>
                                        setPicked((current) => {
                                            const next = new Set(current);

                                            if (checked === true) {
                                                next.add(key);
                                            } else {
                                                next.delete(key);
                                            }

                                            return next;
                                        })
                                    }
                                />
                                <span className="flex-1 text-[15px] font-semibold">
                                    {weekdayName(cell.weekday)}{' '}
                                    {hourLabel(cell.hour)}
                                </span>
                                <span className="font-mono text-xs text-muted-foreground">
                                    {times(cell.score)} ·{' '}
                                    {postsLabel(cell.posts)}
                                </span>
                            </label>
                        );
                    })}
                </fieldset>

                <label className="flex min-h-11 cursor-pointer items-start gap-3 rounded-xl px-2 py-2 hover:bg-white/[0.04]">
                    <Checkbox
                        checked={replace}
                        onCheckedChange={(checked) =>
                            setReplace(checked === true)
                        }
                        className="mt-0.5"
                    />
                    <span className="text-sm">
                        <span className="block font-semibold">
                            Replace the slots this channel has
                        </span>
                        <span className="block text-muted-foreground">
                            Left off, the times are added next to the existing
                            slots.
                        </span>
                    </span>
                </label>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={() => onOpenChange(false)}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="button"
                        onClick={save}
                        disabled={!target || cells.length === 0 || saving}
                        data-test="best-time-slots-save"
                    >
                        {replace ? 'Replace slots' : 'Add slots'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Best time to post: a weekday by hour heatmap of the workspace's own
 * published posts, and the hours that did better than usual. Says so
 * plainly when there are too few posts to tell.
 */
export function BestTimeView({
    bestTime,
    channels,
    chosen,
    timezone,
    workspace,
    canConfigure,
}: Props) {
    const [dialog, setDialog] = useState(false);
    const scope = chosen ? chosen.name : 'all channels';

    if (!bestTime.enough) {
        return (
            <EmptyState title="Not enough posts yet">
                {shortfall(bestTime)}
            </EmptyState>
        );
    }

    const canApply =
        canConfigure &&
        bestTime.top.length > 0 &&
        channels.some((channel) => channel.connected);

    return (
        <>
            <Panel className="grid grid-cols-[minmax(0,1fr)] gap-5 p-4 sm:p-6">
                <div className="grid gap-1 px-1">
                    <h2 className="font-display text-xl font-extrabold tracking-[-0.02em]">
                        When your posts did best
                    </h2>
                    <p className="max-w-[75ch] text-sm text-muted-foreground">
                        From {postsLabel(bestTime.measured)} on {scope},
                        published {dayLabel(bestTime.window.from)} –{' '}
                        {dayLabel(bestTime.window.to)}. Each post's engagement
                        is compared with the usual post of its own channel, so a
                        big channel does not decide the picture. Times are in{' '}
                        {timezoneLabel(timezone, new Date())}.
                        {bestTime.posts > bestTime.measured &&
                            ` ${postsLabel(bestTime.posts - bestTime.measured)} without an engagement number ${bestTime.posts - bestTime.measured === 1 ? 'is' : 'are'} left out.`}
                        {bestTime.truncated &&
                            ' Only the newest posts of these days were read.'}
                    </p>
                </div>

                <Heatmap bestTime={bestTime} timezone={timezone} />

                <ul className="flex flex-wrap gap-x-5 gap-y-2 px-1 text-xs text-muted-foreground">
                    <li className="flex items-center gap-2">
                        <span aria-hidden className="flex gap-0.5">
                            {[0.16, 0.44, 0.72, 1].map((opacity) => (
                                <span
                                    key={opacity}
                                    className="size-3 rounded-[3px] bg-insights"
                                    style={{ opacity }}
                                />
                            ))}
                        </span>
                        Less to more engagement than the usual post
                    </li>
                    <li className="flex items-center gap-2">
                        <span
                            aria-hidden
                            className="size-3 rounded-[3px] border border-dashed border-white/50 bg-white/[0.06]"
                        />
                        Fewer than {bestTime.minimum.cell_posts} posts: too few
                        to tell
                    </li>
                    <li className="flex items-center gap-2">
                        <span
                            aria-hidden
                            className="size-3 rounded-[3px] bg-white/[0.05]"
                        />
                        Nothing published
                    </li>
                </ul>
            </Panel>

            <Panel className="grid grid-cols-[minmax(0,1fr)] gap-4 p-4 sm:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3 px-1">
                    <h2 className="font-display text-xl font-extrabold tracking-[-0.02em]">
                        Best times
                    </h2>
                    {canApply && (
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={() => setDialog(true)}
                            data-test="best-time-apply"
                        >
                            <CalendarClock />
                            Use as queue slots
                        </Button>
                    )}
                </div>

                {bestTime.top.length > 0 ? (
                    <ol className="grid gap-1" data-test="best-time-top">
                        {bestTime.top.map((cell, index) => (
                            <li
                                key={keyOf(cell.weekday, cell.hour)}
                                className="grid grid-cols-[2rem_minmax(0,1fr)_auto] items-center gap-3 rounded-xl px-2 py-2.5"
                            >
                                <span className="grid size-8 place-items-center rounded-full bg-insights font-mono text-sm font-bold text-[#111]">
                                    {index + 1}
                                </span>
                                <span className="min-w-0">
                                    <span className="block truncate text-[15px] font-semibold">
                                        {weekdayName(cell.weekday)}{' '}
                                        {hourLabel(cell.hour)}
                                    </span>
                                    <span className="block truncate text-xs text-muted-foreground">
                                        {postsLabel(cell.posts)} ·{' '}
                                        {exact(Math.round(cell.engagement))}{' '}
                                        engagement on average
                                    </span>
                                </span>
                                <span
                                    className={cn(
                                        'font-mono text-sm tabular-nums',
                                    )}
                                    title={`${times(cell.score)} the engagement of the usual post`}
                                >
                                    {times(cell.score)}
                                    <span className="ml-1 text-xs text-muted-foreground">
                                        usual
                                    </span>
                                </span>
                            </li>
                        ))}
                    </ol>
                ) : (
                    <p className="px-1 pb-2 text-[15px] text-muted-foreground">
                        No hour stands out yet: no weekday and hour with at
                        least {bestTime.minimum.cell_posts} posts did better
                        than the usual post.
                    </p>
                )}

                <p className="px-1 text-xs text-muted-foreground">
                    This is what happened to your own posts, not a forecast. A
                    time with few posts can look good by chance.
                </p>
            </Panel>

            {dialog && (
                <SlotsDialog
                    open={dialog}
                    onOpenChange={setDialog}
                    top={bestTime.top}
                    channels={channels}
                    chosen={chosen}
                    workspace={workspace}
                />
            )}
        </>
    );
}
