import { Link } from '@inertiajs/react';
import { ChevronDown, CircleAlert, Clock, Info } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useId, useState } from 'react';
import { PlatformIcon } from '@/components/zen/platform-icon';
import { ease, fadeUp } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { InsightsChannel, InsightsChannelStatus } from './types';

type Props = {
    channels: InsightsChannel[];
    /** Address of the Channels screen. */
    channelsUrl: string;
    canConnect: boolean;
};

type Tone = 'warn' | 'bad' | 'wait' | 'info';

/**
 * Statuses the person can do something about, or should know about, the
 * most urgent first. `many` is the sentence for a group of channels.
 */
const GROUPS: {
    status: InsightsChannelStatus;
    tone: Tone;
    reconnect: boolean;
    many: (count: number) => string;
}[] = [
    {
        status: 'reconnect',
        tone: 'warn',
        reconnect: true,
        many: (count) =>
            `${count} channels need a reconnect to keep their numbers up to date`,
    },
    {
        status: 'missing_scope',
        tone: 'warn',
        reconnect: true,
        many: (count) =>
            `${count} channels were connected without the permission to read their numbers`,
    },
    {
        status: 'failed',
        tone: 'bad',
        reconnect: false,
        many: (count) => `The last sync failed for ${count} channels`,
    },
    {
        status: 'waiting',
        tone: 'wait',
        reconnect: false,
        many: (count) =>
            `${count} channels were asked by their platform to slow down. Their numbers update again shortly`,
    },
    {
        status: 'pending',
        tone: 'wait',
        reconnect: false,
        many: (count) => `The first sync is on its way for ${count} channels`,
    },
    {
        status: 'disabled',
        tone: 'info',
        reconnect: false,
        many: (count) => `Insights are switched off for ${count} channels`,
    },
    {
        status: 'unsupported',
        tone: 'info',
        reconnect: false,
        many: (count) => `${count} channels do not report insights`,
    },
];

const ICONS = { warn: CircleAlert, bad: CircleAlert, wait: Clock, info: Info };

const reconnectLink =
    'shrink-0 rounded-full border border-white/15 px-4 py-1.5 text-sm font-semibold outline-none hover:bg-white/5 focus-visible:ring-2 focus-visible:ring-foreground';

function ToneIcon({ tone }: { tone: Tone }) {
    const Icon = ICONS[tone];

    return (
        <Icon
            aria-hidden
            className={cn(
                'size-4 shrink-0 text-muted-foreground',
                tone === 'warn' && 'text-warn',
                tone === 'bad' && 'text-bad',
            )}
        />
    );
}

/** One state shared by several channels: a sentence, and the names on demand. */
function Group({
    group,
    channels,
    channelsUrl,
    canConnect,
}: {
    group: (typeof GROUPS)[number];
    channels: InsightsChannel[];
    channelsUrl: string;
    canConnect: boolean;
}) {
    const [open, setOpen] = useState(false);
    const list = useId();

    // A failed sync has its own reason per channel; the others say the same thing.
    const own = group.status === 'failed';

    return (
        <li
            data-test={`insights-notice-${group.status}`}
            className="rounded-2xl border border-white/10 bg-panel/70"
        >
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3">
                <ToneIcon tone={group.tone} />
                <span className="min-w-0 flex-1 basis-64 text-[15px] font-semibold">
                    {group.many(channels.length)}
                </span>
                <button
                    type="button"
                    aria-expanded={open}
                    aria-controls={list}
                    onClick={() => setOpen((value) => !value)}
                    className="inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-1.5 text-sm font-semibold text-muted-foreground outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                >
                    {open ? 'Hide channels' : 'Show channels'}
                    <ChevronDown
                        aria-hidden
                        className={cn(
                            'size-4 transition-transform',
                            open && 'rotate-180',
                        )}
                    />
                </button>
                {group.reconnect && canConnect && (
                    <Link href={channelsUrl} className={reconnectLink}>
                        Reconnect
                    </Link>
                )}
            </div>
            <AnimatePresence initial={false}>
                {open && (
                    <motion.ul
                        id={list}
                        aria-label="Channels"
                        initial={{ height: 0, opacity: 0 }}
                        animate={{ height: 'auto', opacity: 1 }}
                        exit={{ height: 0, opacity: 0 }}
                        transition={ease}
                        className="grid grid-cols-[minmax(0,1fr)] overflow-hidden sm:grid-cols-[repeat(2,minmax(0,1fr))]"
                    >
                        {channels.map((channel) => (
                            <li
                                key={channel.id}
                                className="flex min-w-0 items-center gap-2.5 border-t border-white/[0.06] px-4 py-2.5"
                            >
                                <PlatformIcon
                                    platform={channel.platform}
                                    size="sm"
                                />
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate text-sm font-semibold">
                                        {channel.name}
                                    </span>
                                    {own && channel.message && (
                                        <span className="block text-xs text-muted-foreground">
                                            {channel.message}
                                        </span>
                                    )}
                                </span>
                            </li>
                        ))}
                    </motion.ul>
                )}
            </AnimatePresence>
        </li>
    );
}

/**
 * What is in the way of the channels' numbers: one row per state, however
 * many channels share it, so eight channels in the same state do not push
 * the numbers off the screen. A state only one channel is in names that
 * channel and says its own sentence. A channel that needs a reconnect is
 * not an error: the rest of the screen keeps working.
 */
export function ChannelNotices({ channels, channelsUrl, canConnect }: Props) {
    const groups = GROUPS.map((group) => ({
        group,
        members: channels.filter(
            (channel) => channel.connected && channel.status === group.status,
        ),
    })).filter(({ members }) => members.length > 0);

    if (groups.length === 0) {
        return null;
    }

    return (
        <motion.ul
            variants={fadeUp}
            aria-label="Channels that need attention"
            className="grid grid-cols-[minmax(0,1fr)] gap-2"
        >
            {groups.map(({ group, members }) => {
                if (members.length > 1) {
                    return (
                        <Group
                            key={group.status}
                            group={group}
                            channels={members}
                            channelsUrl={channelsUrl}
                            canConnect={canConnect}
                        />
                    );
                }

                const channel = members[0];

                return (
                    <li
                        key={group.status}
                        data-test={`insights-notice-${group.status}`}
                        className="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-2xl border border-white/10 bg-panel/70 px-4 py-3"
                    >
                        <PlatformIcon platform={channel.platform} size="sm" />
                        <span className="max-w-full truncate text-[15px] font-semibold">
                            {channel.name}
                        </span>
                        <span className="flex min-w-0 flex-1 basis-64 items-center gap-2 text-sm text-muted-foreground">
                            <ToneIcon tone={group.tone} />
                            {channel.message}
                        </span>
                        {group.reconnect && canConnect && (
                            <Link href={channelsUrl} className={reconnectLink}>
                                Reconnect
                            </Link>
                        )}
                    </li>
                );
            })}
        </motion.ul>
    );
}
