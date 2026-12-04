import { motion } from 'motion/react';
import { PlatformIcon, platformName } from '@/components/zen/platform-icon';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { dayLabel, exact, meaning, short, signed, startsLate } from './format';
import type { FollowerSeries, InsightsChannel, InsightsRange } from './types';

type Props = {
    series: FollowerSeries[];
    channels: InsightsChannel[];
    range: InsightsRange;
    onPick: (channelId: string) => void;
};

const WIDTH = 240;
const HEIGHT = 64;
const PAD = 6;

/** The line of one channel, on its own scale. Days nobody read break it. */
function Spark({ points }: { points: FollowerSeries['points'] }) {
    const values = points
        .map((point) => point.followers)
        .filter((value): value is number => value !== null);
    const low = Math.min(...values);
    const high = Math.max(...values);
    const count = points.length;

    const x = (index: number) =>
        count <= 1 ? WIDTH / 2 : (index / (count - 1)) * WIDTH;
    const y = (value: number) =>
        high === low
            ? HEIGHT / 2
            : HEIGHT -
              PAD -
              ((value - low) / (high - low)) * (HEIGHT - PAD * 2);

    const runs: number[][] = [];

    points.forEach((point, index) => {
        if (point.followers === null) {
            return;
        }

        const last = runs[runs.length - 1];

        if (last && last[last.length - 1] === index - 1) {
            last.push(index);
        } else {
            runs.push([index]);
        }
    });

    const line = (run: number[]) =>
        run
            .map(
                (index, position) =>
                    `${position === 0 ? 'M' : 'L'}${x(index).toFixed(1)},${y(points[index].followers ?? 0).toFixed(1)}`,
            )
            .join(' ');

    return (
        <svg
            aria-hidden
            viewBox={`0 0 ${WIDTH} ${HEIGHT}`}
            preserveAspectRatio="none"
            className="h-16 w-full"
        >
            {runs.map((run) =>
                run.length > 1 ? (
                    <motion.path
                        key={run[0]}
                        d={line(run)}
                        fill="none"
                        stroke="var(--color-insights)"
                        strokeWidth={2}
                        strokeLinejoin="round"
                        strokeLinecap="round"
                        vectorEffect="non-scaling-stroke"
                        initial={{ opacity: 0 }}
                        animate={{ opacity: 1 }}
                        transition={ease}
                    />
                ) : (
                    <line
                        key={run[0]}
                        x1={x(run[0]) - 2}
                        x2={x(run[0]) + 2}
                        y1={y(points[run[0]].followers ?? 0)}
                        y2={y(points[run[0]].followers ?? 0)}
                        stroke="var(--color-insights)"
                        strokeWidth={4}
                        strokeLinecap="round"
                        vectorEffect="non-scaling-stroke"
                    />
                ),
            )}
        </svg>
    );
}

/**
 * Follower growth, one small chart per channel. Every chart has its own
 * scale (its lowest to its highest day): they show the shape of each
 * channel's growth, not which channel is bigger. The numbers next to
 * them say that.
 */
export function FollowerGrowth({ series, channels, range, onPick }: Props) {
    const byId = new Map(series.map((item) => [item.channel_id, item]));
    const drawn = channels.filter((channel) => byId.has(channel.id));
    const without = channels.filter(
        (channel) => channel.connected && !byId.has(channel.id),
    );

    return (
        <div className="grid grid-cols-[minmax(0,1fr)] gap-4">
            <div className="grid gap-1 px-1">
                <h2 className="font-display text-xl font-extrabold tracking-[-0.02em]">
                    Follower growth
                </h2>
                <p className="text-sm text-muted-foreground">
                    {dayLabel(range.from)} – {dayLabel(range.to)}. Each chart
                    has its own scale, from that channel's lowest to its highest
                    day.
                </p>
            </div>

            {drawn.length > 0 ? (
                <ul
                    data-test="follower-growth"
                    className="grid grid-cols-[minmax(0,1fr)] gap-3 sm:grid-cols-[repeat(2,minmax(0,1fr))] xl:grid-cols-[repeat(3,minmax(0,1fr))]"
                >
                    {drawn.map((channel) => {
                        const item = byId.get(channel.id);

                        if (!item) {
                            return null;
                        }

                        const known = item.points.filter(
                            (point) => point.followers !== null,
                        );
                        const what = meaning(channel, 'followers');

                        return (
                            <li key={channel.id} className="min-w-0">
                                <button
                                    type="button"
                                    onClick={() => onPick(channel.id)}
                                    className="grid w-full grid-cols-[minmax(0,1fr)] gap-2 rounded-2xl border border-white/[0.07] bg-white/[0.02] p-4 text-left outline-none hover:bg-white/[0.05] focus-visible:ring-2 focus-visible:ring-foreground"
                                >
                                    <span className="flex min-w-0 items-center gap-2.5">
                                        <PlatformIcon
                                            platform={channel.platform}
                                            size="sm"
                                        />
                                        <span className="min-w-0 flex-1 truncate text-[15px] font-semibold">
                                            {channel.name}
                                        </span>
                                    </span>
                                    <span className="flex flex-wrap items-baseline gap-x-2">
                                        <span
                                            title={exact(item.last)}
                                            className="font-display text-3xl leading-none font-extrabold tracking-[-0.03em]"
                                        >
                                            {short(item.last)}
                                        </span>
                                        <span
                                            className={cn(
                                                'font-mono text-sm',
                                                item.change > 0 && 'text-ok',
                                                item.change < 0 && 'text-bad',
                                                item.change === 0 &&
                                                    'text-muted-foreground',
                                            )}
                                        >
                                            {item.change === 0
                                                ? 'No change'
                                                : signed(item.change)}
                                        </span>
                                        {what && (
                                            <span className="text-xs text-muted-foreground">
                                                {what.toLowerCase()}
                                            </span>
                                        )}
                                    </span>
                                    <Spark points={item.points} />
                                    <span className="flex justify-between gap-2 font-mono text-[11px] text-muted-foreground">
                                        <span>
                                            {dayLabel(known[0].date)} ·{' '}
                                            {short(item.first)}
                                        </span>
                                        <span>
                                            {dayLabel(
                                                known[known.length - 1].date,
                                            )}{' '}
                                            · {short(item.last)}
                                        </span>
                                    </span>
                                    {startsLate(channel, range.from) &&
                                        channel.first_day && (
                                            <span className="text-xs text-muted-foreground">
                                                Starts{' '}
                                                {dayLabel(channel.first_day)},
                                                the first sync:{' '}
                                                {platformName(channel.platform)}{' '}
                                                keeps no earlier history.
                                            </span>
                                        )}
                                </button>
                            </li>
                        );
                    })}
                </ul>
            ) : (
                <p className="px-1 text-[15px] text-muted-foreground">
                    No channel reported followers in these days.
                </p>
            )}

            {drawn.length > 0 && without.length > 0 && (
                <p className="px-1 text-xs text-muted-foreground">
                    No follower numbers in these days for{' '}
                    {without.map((channel) => channel.name).join(', ')}.
                </p>
            )}
        </div>
    );
}
