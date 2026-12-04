import { motion } from 'motion/react';
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import type { KeyboardEvent, PointerEvent } from 'react';
import { ease } from '@/lib/motion';
import { dayLabel, exact, longDay, short } from './format';

export type TrendPoint = {
    date: string;
    value: number | null;
    /** Posts published that day, drawn as thin bars under the line. */
    posts: number;
};

type Props = {
    /** The metric's name: "Impressions". */
    label: string;
    points: TrendPoint[];
    /** false for a chart that is not about publishing: no bars, no "posts published". */
    showPosts?: boolean;
    /** "by day" instead of "per day", for totals that only grow. */
    per?: string;
};

const HEIGHT = 240;
const TOP = 16;
const LEFT = 48;
const RIGHT = 12;
/** The band under the plot that holds the posts-per-day bars. */
const BAND = 26;
const AXIS = 22;

/** Round a maximum up to a tidy axis top: 1, 2 or 5 times a power of ten. */
function niceMax(max: number): number {
    if (max <= 0) {
        return 4;
    }

    const power = 10 ** Math.floor(Math.log10(max));
    const step = [1, 2, 5, 10].find((factor) => factor * power >= max) ?? 10;

    return Math.max(4, step * power);
}

export function useWidth() {
    const ref = useRef<HTMLDivElement>(null);
    const [width, setWidth] = useState(720);

    useEffect(() => {
        const element = ref.current;

        if (!element) {
            return;
        }

        const observer = new ResizeObserver(([entry]) =>
            setWidth(Math.max(280, Math.round(entry.contentRect.width))),
        );

        observer.observe(element);

        return () => observer.disconnect();
    }, []);

    return [ref, width] as const;
}

/**
 * One metric over time: a line with a soft area, on one axis that starts at
 * zero. Days nobody reported break the line instead of dropping to zero.
 * Hover, touch or the arrow keys read a day; the same numbers are in a
 * table for screen readers.
 */
export function TrendChart({
    label,
    points,
    showPosts = true,
    per = 'per day',
}: Props) {
    const [ref, width] = useWidth();
    const [active, setActive] = useState<number | null>(null);
    const gradient = useId();

    const plotBottom = HEIGHT - AXIS - BAND;
    const plotWidth = width - LEFT - RIGHT;
    const count = points.length;

    const { max, known } = useMemo(() => {
        const values = points
            .map((point) => point.value)
            .filter((value): value is number => value !== null);

        return { max: niceMax(Math.max(0, ...values)), known: values.length };
    }, [points]);

    const maxPosts = Math.max(1, ...points.map((point) => point.posts));
    const x = (index: number) =>
        LEFT + (count <= 1 ? plotWidth / 2 : (index / (count - 1)) * plotWidth);
    const y = (value: number) =>
        plotBottom - (value / max) * (plotBottom - TOP);

    // One path per unbroken run of days that have a number.
    const runs: number[][] = [];

    points.forEach((point, index) => {
        if (point.value === null) {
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
                    `${position === 0 ? 'M' : 'L'}${x(index).toFixed(1)},${y(points[index].value ?? 0).toFixed(1)}`,
            )
            .join(' ');

    const area = (run: number[]) =>
        `${line(run)} L${x(run[run.length - 1]).toFixed(1)},${plotBottom} L${x(run[0]).toFixed(1)},${plotBottom} Z`;

    const ticks = [0, max / 2, max];
    const labelEvery = Math.max(
        1,
        Math.ceil(count / Math.max(2, Math.floor(plotWidth / 76))),
    );
    const barWidth = Math.max(
        2,
        Math.min(10, (plotWidth / Math.max(1, count)) * 0.5),
    );

    const pick = (event: PointerEvent<SVGSVGElement>) => {
        const box = event.currentTarget.getBoundingClientRect();
        const ratio =
            (event.clientX - box.left - LEFT) / Math.max(1, plotWidth);

        setActive(
            Math.max(0, Math.min(count - 1, Math.round(ratio * (count - 1)))),
        );
    };

    const onKey = (event: KeyboardEvent<SVGSVGElement>) => {
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
            return;
        }

        event.preventDefault();

        const step = event.key === 'ArrowLeft' ? -1 : 1;

        setActive((current) =>
            Math.max(0, Math.min(count - 1, (current ?? count - 1) + step)),
        );
    };

    const point = active === null ? null : (points[active] ?? null);

    if (count === 0) {
        return null;
    }

    return (
        <div ref={ref} className="relative">
            <svg
                role="img"
                tabIndex={0}
                aria-label={`${label} ${per} from ${longDay(points[0].date)} to ${longDay(points[count - 1].date)}. Use the left and right arrow keys to read each day.`}
                width={width}
                height={HEIGHT}
                viewBox={`0 0 ${width} ${HEIGHT}`}
                className="block touch-pan-y rounded-lg outline-none focus-visible:ring-2 focus-visible:ring-foreground/70"
                onPointerMove={pick}
                onPointerDown={pick}
                onPointerLeave={() => setActive(null)}
                onBlur={() => setActive(null)}
                onKeyDown={onKey}
                data-test="trend-chart"
            >
                <defs>
                    <linearGradient id={gradient} x1="0" y1="0" x2="0" y2="1">
                        <stop
                            offset="0%"
                            stopColor="var(--color-insights)"
                            stopOpacity="0.28"
                        />
                        <stop
                            offset="100%"
                            stopColor="var(--color-insights)"
                            stopOpacity="0"
                        />
                    </linearGradient>
                </defs>

                {ticks.map((tick) => (
                    <g key={tick}>
                        <line
                            x1={LEFT}
                            x2={width - RIGHT}
                            y1={y(tick)}
                            y2={y(tick)}
                            stroke="rgb(255 255 255 / 0.07)"
                        />
                        <text
                            x={LEFT - 10}
                            y={y(tick) + 4}
                            textAnchor="end"
                            className="fill-muted-foreground font-mono text-[11px]"
                        >
                            {short(tick)}
                        </text>
                    </g>
                ))}

                {points.map(
                    (item, index) =>
                        showPosts &&
                        item.posts > 0 && (
                            <rect
                                key={item.date}
                                x={x(index) - barWidth / 2}
                                y={
                                    plotBottom +
                                    6 +
                                    (BAND - 8) * (1 - item.posts / maxPosts)
                                }
                                width={barWidth}
                                height={Math.max(
                                    2,
                                    (BAND - 8) * (item.posts / maxPosts),
                                )}
                                rx={Math.min(2, barWidth / 2)}
                                fill="rgb(255 255 255 / 0.28)"
                            />
                        ),
                )}

                {runs.map((run) => (
                    <g key={run[0]}>
                        {run.length > 1 && (
                            <motion.path
                                d={area(run)}
                                fill={`url(#${gradient})`}
                                initial={{ opacity: 0 }}
                                animate={{ opacity: 1 }}
                                transition={{ ...ease, delay: 0.15 }}
                            />
                        )}
                        {run.length > 1 ? (
                            <motion.path
                                d={line(run)}
                                fill="none"
                                stroke="var(--color-insights)"
                                strokeWidth={2}
                                strokeLinejoin="round"
                                strokeLinecap="round"
                                initial={{ pathLength: 0 }}
                                animate={{ pathLength: 1 }}
                                transition={{ duration: 0.6, ease: 'easeOut' }}
                            />
                        ) : (
                            <circle
                                cx={x(run[0])}
                                cy={y(points[run[0]].value ?? 0)}
                                r={4}
                                fill="var(--color-insights)"
                            />
                        )}
                    </g>
                ))}

                {points.map(
                    (item, index) =>
                        (index % labelEvery === 0 || count <= 2) && (
                            <text
                                key={item.date}
                                x={x(index)}
                                y={HEIGHT - 4}
                                textAnchor={
                                    index === 0
                                        ? 'start'
                                        : index === count - 1
                                          ? 'end'
                                          : 'middle'
                                }
                                className="fill-muted-foreground font-mono text-[11px]"
                            >
                                {dayLabel(item.date)}
                            </text>
                        ),
                )}

                {active !== null && point && (
                    <g>
                        <line
                            x1={x(active)}
                            x2={x(active)}
                            y1={TOP}
                            y2={plotBottom + BAND - 2}
                            stroke="rgb(255 255 255 / 0.3)"
                        />
                        {point.value !== null && (
                            <circle
                                cx={x(active)}
                                cy={y(point.value)}
                                r={5}
                                fill="var(--color-insights)"
                                stroke="var(--color-panel)"
                                strokeWidth={2}
                            />
                        )}
                    </g>
                )}
            </svg>

            {known === 0 && (
                <p className="pointer-events-none absolute inset-x-0 top-[38%] text-center text-[15px] text-muted-foreground">
                    No {label.toLowerCase()} reported for these days.
                </p>
            )}

            {active !== null && point && (
                <div
                    role="status"
                    className="pointer-events-none absolute top-2 z-10 min-w-36 rounded-xl border border-white/10 bg-popover px-3 py-2 shadow-xl"
                    style={
                        x(active) > width / 2
                            ? { right: width - x(active) + 12 }
                            : { left: x(active) + 12 }
                    }
                >
                    <p className="font-mono text-xs text-muted-foreground">
                        {longDay(point.date)}
                    </p>
                    <p className="mt-1 flex items-baseline gap-2">
                        <span
                            aria-hidden
                            className="size-2 rounded-full bg-insights"
                        />
                        <span className="font-display text-xl leading-none font-extrabold">
                            {point.value === null
                                ? 'Not reported'
                                : exact(point.value)}
                        </span>
                        <span className="text-xs text-muted-foreground">
                            {label}
                        </span>
                    </p>
                    {showPosts && (
                        <p className="mt-1 text-xs text-muted-foreground">
                            {point.posts === 1
                                ? '1 post published'
                                : `${point.posts} posts published`}
                        </p>
                    )}
                </div>
            )}

            {/* A table is never smaller than its rows, so the hidden box is a div around it. */}
            <div className="sr-only">
                <table>
                    <caption>
                        {label} {per}
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">Day</th>
                            <th scope="col">{label}</th>
                            {showPosts && <th scope="col">Posts published</th>}
                        </tr>
                    </thead>
                    <tbody>
                        {points.map((item) => (
                            <tr key={item.date}>
                                <th scope="row">{longDay(item.date)}</th>
                                <td>
                                    {item.value === null
                                        ? 'Not reported'
                                        : exact(item.value)}
                                </td>
                                {showPosts && <td>{item.posts}</td>}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
