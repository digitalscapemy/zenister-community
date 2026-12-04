import { router } from '@inertiajs/react';
import {
    ChevronRight,
    ExternalLink,
    HeartPulse,
    ListOrdered,
    Pause,
    Play,
    RefreshCw,
    Unplug,
} from 'lucide-react';
import { motion } from 'motion/react';
import { useState } from 'react';
import ChannelController from '@/actions/App/Http/Controllers/Channels/ChannelController';
import { Button } from '@/components/ui/button';
import { PlatformIcon, platformName } from '@/components/zen/platform-icon';
import { healthOf, isPausedForPlan, timeAgo } from '@/features/channels/status';
import { describeWall, todayKey } from '@/features/posts/time';
import { fadeUp, lift } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { Channel, QueuePreview } from '@/types';

/** A channel's queue in one line: how many weekly slots, and the next free one. */
export type ChannelQueueSummary = QueuePreview['data'][number] & {
    timezone: string;
};

type Props = {
    channel: Channel;
    workspace: string;
    /** `undefined` while it loads. */
    queue: ChannelQueueSummary | undefined;
    onQueue: (channel: Channel) => void;
    /** Whether the member may reconnect, pause, check and disconnect. */
    canManage: boolean;
    now: number;
    onReconnect: (channel: Channel) => void;
    onDisconnect: (channel: Channel) => void;
};

function initials(name: string): string {
    return name
        .split(/\s+/)
        .slice(0, 2)
        .map((word) => word[0]?.toUpperCase() ?? '')
        .join('');
}

/** One connected channel: who it is, how healthy it is, and what you can do with it. */
export function ChannelCard({
    channel,
    workspace,
    queue,
    onQueue,
    canManage,
    now,
    onReconnect,
    onDisconnect,
}: Props) {
    const [busy, setBusy] = useState<string | null>(null);
    const [avatarFailed, setAvatarFailed] = useState(false);
    const health = healthOf(channel, now);
    const needsAttention =
        channel.status === 'reconnect_required' || health.label === 'Expiring';
    const args = { current_team: workspace, channel: channel.id };

    const run = (name: string, route: { url: string }) => {
        setBusy(name);
        router.post(
            route.url,
            {},
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    };

    return (
        <motion.li
            layout
            variants={fadeUp}
            {...lift}
            data-test="channel-card"
            className={cn(
                'flex min-w-0 flex-col gap-4 rounded-[22px] border border-white/10 bg-panel/85 p-5 backdrop-blur-xl',
                channel.status === 'reconnect_required' && 'border-bad/40',
                channel.status === 'paused' && 'opacity-80',
                isPausedForPlan(channel) && 'border-warn/40',
            )}
        >
            <div className="flex items-start gap-3.5">
                <span className="relative shrink-0">
                    {channel.avatarUrl && !avatarFailed ? (
                        <img
                            src={channel.avatarUrl}
                            alt=""
                            referrerPolicy="no-referrer"
                            onError={() => setAvatarFailed(true)}
                            className="size-14 rounded-full bg-panel-2 object-cover"
                        />
                    ) : (
                        <span
                            aria-hidden
                            className="grid size-14 place-items-center rounded-full bg-panel-2 font-display text-lg font-extrabold text-muted-foreground"
                        >
                            {initials(channel.name)}
                        </span>
                    )}
                    <PlatformIcon
                        platform={channel.platform}
                        size="sm"
                        className="absolute -right-1 -bottom-1 ring-2 ring-panel"
                    />
                </span>

                <div className="min-w-0 flex-1">
                    <h3 className="truncate font-display text-xl leading-tight font-extrabold tracking-[-0.02em]">
                        {channel.name}
                    </h3>
                    <p className="truncate text-sm text-muted-foreground">
                        {channel.handle ?? platformName(channel.platform)}
                    </p>
                    <p className="mt-0.5 text-[13px] text-muted-foreground">
                        {platformName(channel.platform)}
                        <span className="capitalize">
                            {' · '}
                            {channel.kind}
                        </span>
                    </p>
                </div>

                {channel.profileUrl && (
                    <a
                        href={channel.profileUrl}
                        target="_blank"
                        rel="noreferrer noopener"
                        aria-label={`Open ${channel.name} on ${platformName(channel.platform)}`}
                        className="grid size-10 shrink-0 place-items-center rounded-full text-muted-foreground transition-colors outline-none hover:bg-white/5 hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                    >
                        <ExternalLink className="size-4" />
                    </a>
                )}
            </div>

            <div className="grid gap-1.5">
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                    <span
                        data-test="channel-status"
                        className="inline-flex h-8 items-center gap-2 rounded-full border border-white/10 bg-panel-2 px-3 text-sm font-semibold"
                        style={{ color: health.color }}
                    >
                        <span
                            aria-hidden
                            className="size-2 rounded-full"
                            style={{ background: health.color }}
                        />
                        {health.label}
                    </span>
                    <span className="text-[13px] text-muted-foreground">
                        {channel.lastHealthCheckAt
                            ? `Checked ${timeAgo(
                                  channel.lastHealthCheckAt,
                                  // A check is never in the future: a clock that
                                  // runs ahead reads as "just now".
                                  Math.max(
                                      now,
                                      new Date(
                                          channel.lastHealthCheckAt,
                                      ).getTime(),
                                  ),
                              )}`
                            : 'Not checked yet'}
                    </span>
                </div>
                {health.detail && (
                    <p className="text-sm text-pretty text-muted-foreground">
                        {health.detail}
                    </p>
                )}
            </div>

            <button
                type="button"
                data-test="channel-queue"
                onClick={() => onQueue(channel)}
                className="grid grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-3 rounded-2xl border border-white/10 bg-panel-2 px-3.5 py-2.5 text-left transition-colors outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-foreground"
            >
                <ListOrdered className="size-4.5 text-muted-foreground" />
                <span className="min-w-0">
                    <span className="block text-sm font-semibold">
                        Queue slots
                    </span>
                    <span className="block truncate text-[13px] text-muted-foreground">
                        {queue === undefined
                            ? 'Weekly times this channel posts from its queue'
                            : queue.slots === 0
                              ? 'None yet. Add times to use the queue.'
                              : `${queue.slots} a week${
                                    queue.next
                                        ? ` · next free ${describeWall(queue.next.local_time.slice(0, 16), todayKey(queue.timezone))}`
                                        : ''
                                }`}
                    </span>
                </span>
                <ChevronRight className="size-4 text-muted-foreground" />
            </button>

            {canManage && (
                <div className="mt-auto flex flex-wrap gap-2 border-t border-white/10 pt-4">
                    <Button
                        size="sm"
                        variant={needsAttention ? 'default' : 'secondary'}
                        onClick={() => onReconnect(channel)}
                    >
                        <RefreshCw />
                        Reconnect
                    </Button>

                    {channel.status === 'active' && (
                        <Button
                            size="sm"
                            variant="secondary"
                            disabled={busy !== null}
                            onClick={() =>
                                run('pause', ChannelController.pause(args))
                            }
                        >
                            <Pause />
                            Pause
                        </Button>
                    )}

                    {channel.status === 'paused' && (
                        <Button
                            size="sm"
                            variant="secondary"
                            disabled={busy !== null}
                            onClick={() =>
                                run('resume', ChannelController.resume(args))
                            }
                        >
                            <Play />
                            Resume
                        </Button>
                    )}

                    <Button
                        size="sm"
                        variant="secondary"
                        disabled={busy !== null}
                        onClick={() =>
                            run('check', ChannelController.check(args))
                        }
                    >
                        <HeartPulse
                            className={cn(busy === 'check' && 'animate-pulse')}
                        />
                        {busy === 'check' ? 'Checking' : 'Check now'}
                    </Button>

                    <Button
                        size="sm"
                        variant="ghost"
                        className="text-muted-foreground hover:text-bad sm:ml-auto"
                        onClick={() => onDisconnect(channel)}
                    >
                        <Unplug />
                        Disconnect
                    </Button>
                </div>
            )}
        </motion.li>
    );
}
