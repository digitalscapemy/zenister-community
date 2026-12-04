import { motion } from 'motion/react';
import { PlatformIcon, platformName } from '@/components/zen/platform-icon';
import { spring } from '@/lib/motion';
import { exact, meaning, metricLabel, short } from './format';
import { MetricNote } from './metric-note';
import type { InsightsChannel, InsightsChannelRow, MetricKey } from './types';

type Props = {
    metric: MetricKey;
    channels: InsightsChannel[];
    rows: Map<string, InsightsChannelRow>;
    onPick: (channelId: string) => void;
};

/**
 * Channels side by side for one metric: one bar each, longest first, all
 * on the same scale from zero. A channel whose platform does not report
 * the metric keeps its row, with a dash instead of a bar.
 */
export function ChannelBars({ metric, channels, rows, onPick }: Props) {
    const items = channels
        .map((channel) => ({
            channel,
            value: rows.get(channel.id)?.totals[metric] ?? null,
        }))
        .sort((a, b) => (b.value ?? -1) - (a.value ?? -1));

    const max = Math.max(1, ...items.map((item) => item.value ?? 0));
    const label = metricLabel(metric);

    return (
        <ul aria-label={`${label} by channel`} className="grid gap-1">
            {items.map(({ channel, value }) => (
                <li key={channel.id}>
                    <button
                        type="button"
                        onClick={() => onPick(channel.id)}
                        title={
                            value === null
                                ? (channel.notes[metric] ??
                                  `${platformName(channel.platform)} does not report this metric`)
                                : `${channel.name}: ${exact(value)} ${label.toLowerCase()}`
                        }
                        className="group grid w-full grid-cols-[minmax(0,11rem)_minmax(0,1fr)_4.5rem] items-center gap-3 rounded-xl px-2 py-2 text-left outline-none hover:bg-white/[0.04] focus-visible:ring-2 focus-visible:ring-foreground"
                    >
                        <span className="flex min-w-0 items-center gap-2.5">
                            <PlatformIcon
                                platform={channel.platform}
                                size="sm"
                            />
                            <span className="min-w-0 truncate text-[15px] font-semibold">
                                {channel.name}
                            </span>
                        </span>
                        <span
                            aria-hidden
                            className="h-3 overflow-hidden rounded-r-[4px] bg-white/[0.04]"
                        >
                            {value !== null && value > 0 && (
                                <motion.span
                                    className="block h-full rounded-r-[4px] bg-insights group-hover:brightness-110"
                                    initial={{ width: 0 }}
                                    animate={{
                                        width: `${Math.max(1.5, (value / max) * 100)}%`,
                                    }}
                                    transition={spring}
                                />
                            )}
                        </span>
                        <span className="text-right font-mono text-sm tabular-nums">
                            {short(value)}
                            {value !== null && (
                                <MetricNote note={meaning(channel, metric)} />
                            )}
                        </span>
                    </button>
                </li>
            ))}
        </ul>
    );
}
