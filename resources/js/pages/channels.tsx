import { Head, usePage } from '@inertiajs/react';
import { CircleAlert, CircleCheck, Plus, X } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { PageTitle } from '@/components/zen/page-title';
import { Panel } from '@/components/zen/panel';
import { Screen } from '@/components/zen/screen';
import { ChannelCard } from '@/features/channels/channel-card';
import type { ChannelQueueSummary } from '@/features/channels/channel-card';
import { ConnectDialog } from '@/features/channels/connect-dialog';
import { DisconnectDialog } from '@/features/channels/disconnect-dialog';
import { PlanPausedNotice } from '@/features/channels/plan-paused-notice';
import { PlatformPicker } from '@/features/channels/platform-picker';
import { QueueSlotsDialog } from '@/features/channels/queue-slots-dialog';
import { previewQueue } from '@/features/posts/timing-api';
import { useCan } from '@/hooks/use-can';
import { ease, fadeUp, stagger } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type {
    Channel,
    ChannelLimit,
    ChannelNotice,
    ConnectorPlatform,
    PendingCode,
} from '@/types';

type Props = {
    channels: Channel[];
    platforms: ConnectorPlatform[];
    limit: ChannelLimit;
    pendingCode: PendingCode | null;
    notice: ChannelNotice | null;
};

type Connecting = { platform: string; reconnect: string | null };

/** The platform named in `?connect=`, so a link can open its dialog. */
function requestedPlatform(): string | null {
    if (typeof window === 'undefined') {
        return null;
    }

    return new URLSearchParams(window.location.search).get('connect');
}

export default function Channels({
    channels,
    platforms,
    limit,
    pendingCode,
    notice,
}: Props) {
    const { currentTeam } = usePage().props;
    const can = useCan();
    const workspace = currentTeam?.slug ?? '';
    const canManage = can('channel:connect');
    const [now] = useState(() => Date.now());
    const pickerRef = useRef<HTMLElement>(null);

    const [connecting, setConnecting] = useState<Connecting | null>(() => {
        const platform = pendingCode?.platform ?? requestedPlatform();

        return platform
            ? { platform, reconnect: pendingCode?.channelId ?? null }
            : null;
    });
    const [disconnecting, setDisconnecting] = useState<string | null>(null);
    const [queueing, setQueueing] = useState<string | null>(null);
    const [queues, setQueues] = useState<Record<string, ChannelQueueSummary>>(
        {},
    );
    const [queueTick, setQueueTick] = useState(0);
    const channelCount = channels.length;

    // Each card's "Queue slots" line. A failure only leaves the line generic.
    useEffect(() => {
        if (workspace === '' || channelCount === 0) {
            return;
        }

        const controller = new AbortController();

        previewQueue(workspace, null, controller.signal)
            .then((preview) =>
                setQueues(
                    Object.fromEntries(
                        preview.data.map((item) => [
                            item.channel_id,
                            { ...item, timezone: preview.timezone },
                        ]),
                    ),
                ),
            )
            .catch(() => undefined);

        return () => controller.abort();
    }, [workspace, channelCount, queueTick]);
    const [noticeOpen, setNoticeOpen] = useState(true);

    const limitReached = limit.allowed !== null && limit.used >= limit.allowed;
    const canAdd = canManage && !limitReached;
    const hasChannels = channels.length > 0;
    const anyAvailable = platforms.some(
        (platform) => platform.availability === 'available',
    );

    const connectingPlatform =
        platforms.find(
            (platform) =>
                platform.platform === connecting?.platform &&
                platform.availability === 'available',
        ) ?? null;
    const reconnectChannel =
        channels.find((channel) => channel.id === connecting?.reconnect) ??
        null;
    const disconnectChannel =
        channels.find((channel) => channel.id === disconnecting) ?? null;
    const queueChannel =
        channels.find((channel) => channel.id === queueing) ?? null;

    const usage =
        limit.allowed === null
            ? `${limit.used} ${limit.used === 1 ? 'channel' : 'channels'}`
            : `${limit.used} of ${limit.allowed} channels`;

    return (
        <>
            <Head title="Channels" />
            <Screen section="channels">
                <PageTitle lead="Your" accent="channels">
                    <span
                        data-test="channel-usage"
                        className={cn(
                            'inline-flex h-11 items-center gap-2.5 rounded-full border border-white/10 bg-panel/85 px-4 text-sm font-semibold backdrop-blur-xl',
                            limitReached && 'border-warn/50 text-warn',
                        )}
                    >
                        {limit.allowed !== null && (
                            <span
                                aria-hidden
                                className="h-1.5 w-14 overflow-hidden rounded-full bg-white/10"
                            >
                                <span
                                    className="block h-full rounded-full"
                                    style={{
                                        width: `${Math.min(100, (limit.used / Math.max(1, limit.allowed)) * 100)}%`,
                                        background: limitReached
                                            ? 'var(--color-warn)'
                                            : 'var(--color-channels)',
                                    }}
                                />
                            </span>
                        )}
                        {usage}
                    </span>
                    {hasChannels && canManage && (
                        <Button
                            data-test="add-channel"
                            disabled={!canAdd}
                            onClick={() =>
                                pickerRef.current?.scrollIntoView({
                                    behavior: 'smooth',
                                    block: 'start',
                                })
                            }
                        >
                            <Plus />
                            Add channel
                        </Button>
                    )}
                </PageTitle>

                <PlanPausedNotice
                    channels={channels}
                    limit={limit}
                    workspace={workspace}
                    canManage={canManage}
                />

                <AnimatePresence initial={false}>
                    {notice && noticeOpen && (
                        <motion.div
                            role={notice.type === 'error' ? 'alert' : 'status'}
                            data-test="channel-notice"
                            initial={{ opacity: 0, y: -8 }}
                            animate={{ opacity: 1, y: 0 }}
                            exit={{ opacity: 0, y: -8 }}
                            transition={ease}
                            className={cn(
                                'flex flex-wrap items-center gap-3 rounded-[20px] border px-4 py-3.5 text-[15px] font-medium',
                                notice.type === 'error'
                                    ? 'border-bad/40 bg-bad/10 text-bad'
                                    : 'border-ok/30 bg-ok/10 text-ok',
                            )}
                        >
                            {notice.type === 'error' ? (
                                <CircleAlert className="size-5 shrink-0" />
                            ) : (
                                <CircleCheck className="size-5 shrink-0" />
                            )}
                            <span className="min-w-0 flex-1 basis-56 text-pretty">
                                {notice.message}
                            </span>
                            {notice.type === 'error' &&
                                notice.platform &&
                                canAdd && (
                                    <Button
                                        size="sm"
                                        variant="secondary"
                                        onClick={() =>
                                            setConnecting({
                                                platform:
                                                    notice.platform as string,
                                                reconnect: null,
                                            })
                                        }
                                    >
                                        Try again
                                    </Button>
                                )}
                            <button
                                type="button"
                                aria-label="Dismiss"
                                onClick={() => setNoticeOpen(false)}
                                className="grid size-9 place-items-center rounded-full text-current outline-none hover:bg-white/10 focus-visible:ring-2 focus-visible:ring-foreground"
                            >
                                <X className="size-4" />
                            </button>
                        </motion.div>
                    )}
                </AnimatePresence>

                {hasChannels ? (
                    <motion.ul
                        variants={stagger}
                        className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3"
                    >
                        {channels.map((channel) => (
                            <ChannelCard
                                key={channel.id}
                                channel={channel}
                                workspace={workspace}
                                queue={queues[channel.id]}
                                onQueue={(target) => setQueueing(target.id)}
                                canManage={canManage}
                                now={now}
                                onReconnect={(target) =>
                                    setConnecting({
                                        platform: target.platform,
                                        reconnect: target.id,
                                    })
                                }
                                onDisconnect={(target) =>
                                    setDisconnecting(target.id)
                                }
                            />
                        ))}
                    </motion.ul>
                ) : (
                    <Panel
                        data-test="channels-empty"
                        className="relative overflow-hidden p-6 sm:p-8"
                    >
                        <div
                            aria-hidden
                            className="pointer-events-none absolute -top-24 -right-16 size-72 rounded-full opacity-40 blur-3xl"
                            style={{
                                background:
                                    'radial-gradient(circle, var(--color-channels), transparent 70%)',
                            }}
                        />
                        <p className="relative text-xs font-semibold tracking-[0.08em] text-(--c) uppercase">
                            Nothing connected yet
                        </p>
                        <h2 className="relative mt-2 max-w-[20ch] font-display text-[clamp(1.6rem,3.4vw,2.3rem)] leading-[1.05] font-extrabold tracking-[-0.03em] text-balance">
                            Connect the places you post to
                        </h2>
                        <p className="relative mt-3 max-w-[58ch] text-[15px] text-pretty text-muted-foreground">
                            {canManage
                                ? 'Pick a platform below. Each account you connect becomes a channel you can write for and schedule to.'
                                : 'No channels are connected to this workspace yet. An owner or admin can connect them.'}
                        </p>
                    </Panel>
                )}

                {(canManage || !hasChannels) && (
                    <motion.section
                        ref={pickerRef}
                        variants={fadeUp}
                        className="scroll-mt-6"
                        aria-labelledby="add-channel-heading"
                    >
                        <div className="mb-4 flex flex-wrap items-baseline gap-x-3 gap-y-1">
                            <h2
                                id="add-channel-heading"
                                className="font-display text-[22px] font-extrabold tracking-[-0.02em]"
                            >
                                {hasChannels
                                    ? 'Add a channel'
                                    : 'Choose a platform'}
                            </h2>
                            <span className="text-sm text-muted-foreground">
                                14 platforms
                            </span>
                        </div>

                        {limitReached && canManage && (
                            <p
                                data-test="channel-limit-note"
                                className="mb-4 rounded-2xl border border-warn/40 bg-warn/10 px-4 py-3 text-[15px] font-medium text-pretty text-warn"
                            >
                                All {limit.allowed} channels of your plan are in
                                use. Upgrade the plan or disconnect a channel to
                                add another. Reconnecting an existing channel
                                still works.
                            </p>
                        )}

                        {canManage && !anyAvailable && (
                            <p
                                data-test="no-platform-note"
                                className="mb-4 max-w-[62ch] text-[15px] text-pretty text-muted-foreground"
                            >
                                No platform is open for connecting yet. Each one
                                unlocks here as soon as it has been set up.
                            </p>
                        )}

                        {!canManage && (
                            <p className="mb-4 text-[15px] text-muted-foreground">
                                Your role can view channels. Connecting them is
                                for owners and admins.
                            </p>
                        )}

                        <PlatformPicker
                            platforms={platforms}
                            canConnect={canAdd}
                            onPick={(platform) =>
                                setConnecting({
                                    platform: platform.platform,
                                    reconnect: null,
                                })
                            }
                        />
                    </motion.section>
                )}
            </Screen>

            <ConnectDialog
                platform={connectingPlatform}
                reconnect={reconnectChannel}
                pendingCode={pendingCode}
                workspace={workspace}
                onClose={() => setConnecting(null)}
            />
            <DisconnectDialog
                channel={disconnectChannel}
                workspace={workspace}
                onClose={() => setDisconnecting(null)}
            />
            <QueueSlotsDialog
                channel={queueChannel}
                workspace={workspace}
                onClose={() => setQueueing(null)}
                onSaved={() => setQueueTick((tick) => tick + 1)}
            />
        </>
    );
}
