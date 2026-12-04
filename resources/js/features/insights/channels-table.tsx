import { ArrowDown, ArrowUp } from 'lucide-react';
import { useState } from 'react';
import { platformName } from '@/components/zen/platform-icon';
import { ChannelAvatar } from '@/features/posts/post-bits';
import { cn } from '@/lib/utils';
import {
    dayLabel,
    exact,
    meaning,
    rate,
    short,
    signed,
    startsLate,
} from './format';
import { MetricNote } from './metric-note';
import type { InsightsChannel, InsightsChannelRow, MetricKey } from './types';

type Props = {
    channels: InsightsChannel[];
    rows: Map<string, InsightsChannelRow>;
    onPick: (channelId: string) => void;
    /** The first day shown (`YYYY-MM-DD`): a channel whose numbers start later says so. */
    from: string;
};

type Column =
    | 'followers'
    | 'posts'
    | 'impressions'
    | 'reach'
    | 'engagement'
    | 'engagement_rate'
    | 'clicks';

const COLUMNS: { key: Column; label: string }[] = [
    { key: 'followers', label: 'Followers' },
    { key: 'posts', label: 'Posts' },
    { key: 'impressions', label: 'Impressions' },
    { key: 'reach', label: 'Reach' },
    { key: 'engagement', label: 'Engagement' },
    { key: 'engagement_rate', label: 'Eng. rate' },
    { key: 'clicks', label: 'Clicks' },
];

function valueOf(
    row: InsightsChannelRow | undefined,
    column: Column,
): number | null {
    if (!row) {
        return null;
    }

    if (column === 'posts') {
        return row.posts;
    }

    if (column === 'engagement_rate') {
        return row.engagement_rate;
    }

    return row.totals[column];
}

/** One row per channel; any column sorts. A row opens that channel. */
export function ChannelsTable({ channels, rows, onPick, from }: Props) {
    const [sort, setSort] = useState<{ column: Column; down: boolean }>({
        column: 'impressions',
        down: true,
    });

    const sorted = [...channels].sort((a, b) => {
        const left = valueOf(rows.get(a.id), sort.column);
        const right = valueOf(rows.get(b.id), sort.column);

        // Channels without the number stay at the bottom either way.
        if (left === null || right === null) {
            return left === right ? 0 : left === null ? 1 : -1;
        }

        return sort.down ? right - left : left - right;
    });

    return (
        <div className="-mx-2 overflow-x-auto">
            <table className="w-full min-w-[760px] border-separate border-spacing-0 text-[15px]">
                <caption className="sr-only">
                    Channels with their numbers for the chosen days
                </caption>
                <thead>
                    <tr>
                        <th
                            scope="col"
                            className="px-2 pb-3 text-left text-xs font-semibold text-muted-foreground"
                        >
                            Channel
                        </th>
                        {COLUMNS.map(({ key, label }) => (
                            <th
                                key={key}
                                scope="col"
                                aria-sort={
                                    sort.column === key
                                        ? sort.down
                                            ? 'descending'
                                            : 'ascending'
                                        : 'none'
                                }
                                className="px-2 pb-3 text-right"
                            >
                                <button
                                    type="button"
                                    onClick={() =>
                                        setSort((current) => ({
                                            column: key,
                                            down:
                                                current.column === key
                                                    ? !current.down
                                                    : true,
                                        }))
                                    }
                                    className={cn(
                                        'inline-flex items-center gap-1 rounded-md text-xs font-semibold outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground',
                                        sort.column === key
                                            ? 'text-foreground'
                                            : 'text-muted-foreground',
                                    )}
                                >
                                    {label}
                                    {sort.column === key &&
                                        (sort.down ? (
                                            <ArrowDown className="size-3" />
                                        ) : (
                                            <ArrowUp className="size-3" />
                                        ))}
                                </button>
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {sorted.map((channel) => {
                        const row = rows.get(channel.id);
                        const note = (metric: MetricKey) =>
                            channel.notes[metric] ??
                            `${platformName(channel.platform)} does not report this metric`;

                        return (
                            <tr
                                key={channel.id}
                                data-test="insights-channel-row"
                                className="group"
                            >
                                <th
                                    scope="row"
                                    className="rounded-l-xl border-t border-white/[0.06] px-2 py-3 text-left font-normal group-hover:bg-white/[0.04]"
                                >
                                    <button
                                        type="button"
                                        onClick={() => onPick(channel.id)}
                                        className="flex max-w-64 items-center gap-3 rounded-lg text-left outline-none focus-visible:ring-2 focus-visible:ring-foreground"
                                    >
                                        <ChannelAvatar
                                            channel={channel}
                                            size="sm"
                                        />
                                        <span className="min-w-0">
                                            <span className="block truncate font-semibold">
                                                {channel.name}
                                            </span>
                                            <span className="block truncate text-xs text-muted-foreground">
                                                {channel.connected
                                                    ? (channel.handle ??
                                                      platformName(
                                                          channel.platform,
                                                      ))
                                                    : 'Disconnected'}
                                            </span>
                                            {row &&
                                                startsLate(channel, from) &&
                                                channel.first_day && (
                                                    <span
                                                        data-test="history-note"
                                                        title={`${platformName(channel.platform)} keeps no history: these numbers start with the first sync. Earlier days are empty, not zero.`}
                                                        className="block truncate text-xs text-warn"
                                                    >
                                                        Numbers since{' '}
                                                        {dayLabel(
                                                            channel.first_day,
                                                        )}
                                                    </span>
                                                )}
                                        </span>
                                    </button>
                                </th>
                                {COLUMNS.map(({ key }) => {
                                    const value = valueOf(row, key);
                                    const metric =
                                        key === 'posts' ||
                                        key === 'engagement_rate'
                                            ? null
                                            : key;

                                    return (
                                        <td
                                            key={key}
                                            title={
                                                value === null && metric
                                                    ? note(metric)
                                                    : value !== null &&
                                                        key !==
                                                            'engagement_rate'
                                                      ? exact(value)
                                                      : undefined
                                            }
                                            className={cn(
                                                'border-t border-white/[0.06] px-2 py-3 text-right font-mono text-sm tabular-nums group-hover:bg-white/[0.04] last:rounded-r-xl',
                                                value === null &&
                                                    'text-muted-foreground/60',
                                            )}
                                        >
                                            {key === 'engagement_rate'
                                                ? rate(value)
                                                : short(value)}
                                            {key === 'followers' &&
                                                row?.follower_change !== null &&
                                                row?.follower_change !==
                                                    undefined &&
                                                row.follower_change !== 0 && (
                                                    <span
                                                        className={cn(
                                                            'ml-1.5 text-xs',
                                                            row.follower_change >
                                                                0
                                                                ? 'text-ok'
                                                                : 'text-bad',
                                                        )}
                                                    >
                                                        {signed(
                                                            row.follower_change,
                                                        )}
                                                    </span>
                                                )}
                                            {value !== null && metric && (
                                                <MetricNote
                                                    note={meaning(
                                                        channel,
                                                        metric,
                                                    )}
                                                />
                                            )}
                                        </td>
                                    );
                                })}
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}
