import { ArrowDownRight, ArrowUpRight, Minus } from 'lucide-react';
import { motion } from 'motion/react';
import { fadeUp, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { METRICS, delta, exact, short, signed } from './format';
import type { Delta } from './format';
import { MetricNote } from './metric-note';
import type { InsightsSummary, MetricKey } from './types';

type Props = {
    summary: InsightsSummary;
    selected: MetricKey;
    onSelect: (metric: MetricKey) => void;
    /** Why a metric has no number: shown instead of the comparison. */
    missing: (metric: MetricKey) => string | null;
    /** What the number really is where its name says something else: "Video views for YouTube". */
    meaning?: (metric: MetricKey) => { note: string; detail?: string } | null;
    /** Why the comparison is not like for like, e.g. a channel whose history starts inside the days compared. */
    caveat?: (metric: MetricKey) => string | null;
};

function Change({ change }: { change: Delta }) {
    const Icon =
        change.direction === 'up'
            ? ArrowUpRight
            : change.direction === 'down'
              ? ArrowDownRight
              : Minus;

    return (
        <span
            className={cn(
                'inline-flex items-center gap-1 font-mono text-xs',
                change.direction === 'up' && 'text-ok',
                change.direction === 'down' && 'text-bad',
                change.direction === 'flat' && 'text-muted-foreground',
            )}
        >
            <Icon aria-hidden className="size-3.5" />
            {change.text}
            <span className="sr-only">
                {change.direction === 'up'
                    ? 'up'
                    : change.direction === 'down'
                      ? 'down'
                      : 'no change'}{' '}
                against the previous period
            </span>
        </span>
    );
}

/**
 * The five uniform metrics as big inline numbers. Each is a button that
 * picks what the chart below shows.
 */
export function MetricStrip({
    summary,
    selected,
    onSelect,
    missing,
    meaning,
    caveat,
}: Props) {
    return (
        <motion.div
            variants={fadeUp}
            role="group"
            aria-label="Metrics"
            className="grid grid-cols-[repeat(2,minmax(0,1fr))] gap-x-2 gap-y-1 sm:grid-cols-3 lg:grid-cols-5"
        >
            {METRICS.map(({ key, label }) => {
                const value = summary.totals[key];
                const active = selected === key;

                // Followers are a level: show how many were gained, not a percentage of nothing.
                const change =
                    key === 'followers'
                        ? summary.follower_change === null
                            ? null
                            : ({
                                  text: signed(summary.follower_change),
                                  direction:
                                      summary.follower_change > 0
                                          ? 'up'
                                          : summary.follower_change < 0
                                            ? 'down'
                                            : 'flat',
                              } satisfies Delta)
                        : delta(value, summary.previous[key]);

                return (
                    <button
                        key={key}
                        type="button"
                        aria-pressed={active}
                        data-test={`metric-${key}`}
                        onClick={() => onSelect(key)}
                        className={cn(
                            'relative flex min-w-0 flex-col items-start gap-1.5 rounded-2xl px-3 py-3 text-left break-words sm:px-4 sm:py-3.5 outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                            !active && 'hover:bg-white/[0.04]',
                        )}
                    >
                        {active && (
                            <motion.span
                                layoutId="insights-metric"
                                transition={spring}
                                className="absolute inset-0 rounded-2xl border border-insights/40 bg-insights/[0.07]"
                            />
                        )}
                        <span
                            className={cn(
                                'relative text-sm font-semibold',
                                active
                                    ? 'text-foreground'
                                    : 'text-muted-foreground',
                            )}
                        >
                            {label}
                        </span>
                        <span
                            title={value === null ? undefined : exact(value)}
                            className={cn(
                                'relative font-display text-[clamp(1.9rem,3.6vw,2.6rem)] leading-none font-extrabold tracking-[-0.03em]',
                                value === null && 'text-muted-foreground/60',
                            )}
                        >
                            {short(value)}
                        </span>
                        {value !== null && (
                            <MetricNote
                                note={meaning?.(key)?.note ?? null}
                                detail={meaning?.(key)?.detail}
                                className="relative"
                            />
                        )}
                        <span className="relative min-h-4 text-xs text-muted-foreground">
                            {value === null ? (
                                (missing(key) ?? 'Not reported yet')
                            ) : change ? (
                                <Change change={change} />
                            ) : (
                                'No earlier period to compare'
                            )}
                        </span>
                        {value !== null && change && caveat?.(key) && (
                            <span
                                data-test="metric-caveat"
                                className="relative text-[11px] leading-tight text-warn"
                            >
                                {caveat(key)}
                            </span>
                        )}
                    </button>
                );
            })}
        </motion.div>
    );
}
