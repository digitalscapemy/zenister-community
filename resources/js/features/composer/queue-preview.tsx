import { Link } from '@inertiajs/react';
import { ArrowRight, CircleAlert } from 'lucide-react';
import { motion } from 'motion/react';
import { useEffect, useState } from 'react';
import { Spinner } from '@/components/ui/spinner';
import { errorMessage, isAbort } from '@/features/posts/api';
import { ChannelAvatar } from '@/features/posts/post-bits';
import { describeWall, todayKey } from '@/features/posts/time';
import { previewQueue } from '@/features/posts/timing-api';
import { fadeUp, stagger } from '@/lib/motion';
import { channels as channelsPage } from '@/routes';
import type { ComposerChannel, QueuePreview } from '@/types';

export type QueuePreviewState = {
    loading: boolean;
    error: string | null;
    /** What the server said for the channels asked about last. */
    preview: QueuePreview | null;
    /** Channels on screen that have no queue slots. */
    missing: string[];
    /** True once every channel on screen has an answer and a slot. */
    ready: boolean;
};

/**
 * The slot each picked channel would give this post, asked again whenever
 * the channels change. Only asked while "Next free slot" is the choice.
 */
export function useQueuePreview(
    workspace: string,
    channelIds: string[],
    enabled: boolean,
): QueuePreviewState {
    const key = [...channelIds].sort().join(',');
    const [state, setState] = useState<{
        key: string;
        preview: QueuePreview | null;
        error: string | null;
    }>({ key: '', preview: null, error: null });

    useEffect(() => {
        if (!enabled || key === '' || workspace === '') {
            return;
        }

        const controller = new AbortController();

        previewQueue(workspace, key.split(','), controller.signal)
            .then((preview) => setState({ key, preview, error: null }))
            .catch((problem: unknown) => {
                if (!isAbort(problem)) {
                    setState({
                        key,
                        preview: null,
                        error: errorMessage(problem),
                    });
                }
            });

        return () => controller.abort();
    }, [workspace, key, enabled]);

    const current = state.key === key ? state : null;
    const preview = current?.preview ?? null;
    const answered = new Map(
        (preview?.data ?? []).map((item) => [item.channel_id, item]),
    );
    const missing = preview
        ? channelIds.filter((id) => (answered.get(id)?.slots ?? 0) === 0)
        : [];

    return {
        loading: enabled && key !== '' && current === null,
        error: current?.error ?? null,
        preview,
        missing,
        ready:
            preview !== null &&
            channelIds.length > 0 &&
            channelIds.every((id) => answered.get(id)?.next),
    };
}

type Props = {
    state: QueuePreviewState;
    channels: ComposerChannel[];
    workspace: string;
};

/** "Next free slot", spelled out: the time each channel would get, before anything is confirmed. */
export function QueuePreviewList({
    state,
    channels,
    workspace: _workspace,
}: Props) {
    if (channels.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                Pick a channel first to see its next free slot.
            </p>
        );
    }

    if (state.error) {
        return (
            <p
                role="alert"
                className="flex items-start gap-2 text-sm font-medium text-pretty text-bad"
            >
                <CircleAlert className="mt-0.5 size-4 shrink-0" />
                {state.error}
            </p>
        );
    }

    if (state.preview === null) {
        return (
            <p className="flex items-center gap-2 text-sm text-muted-foreground">
                <Spinner className="size-4" />
                Looking up the next free slots
            </p>
        );
    }

    const { preview } = state;
    const today = todayKey(preview.timezone);

    return (
        <div className="grid gap-2.5">
            <motion.ul
                variants={stagger}
                initial="hidden"
                animate="show"
                className="grid gap-2"
                data-test="queue-preview"
            >
                {channels.map((channel) => {
                    const item = preview.data.find(
                        (entry) => entry.channel_id === channel.id,
                    );

                    return (
                        <motion.li
                            key={channel.id}
                            variants={fadeUp}
                            data-test="queue-preview-channel"
                            data-has-slot={Boolean(item?.next)}
                            className="flex flex-wrap items-center gap-x-3 gap-y-1.5"
                        >
                            <ChannelAvatar channel={channel} size="sm" />
                            <span className="min-w-0 flex-1 basis-28 truncate text-[15px] font-semibold">
                                {channel.name}
                            </span>
                            {item?.next ? (
                                <span className="font-mono text-sm font-medium">
                                    {describeWall(
                                        item.next.local_time.slice(0, 16),
                                        today,
                                    )}
                                </span>
                            ) : (
                                <span className="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-sm font-medium text-warn">
                                    {(item?.slots ?? 0) === 0
                                        ? 'No queue slots yet'
                                        : 'Every slot is taken'}
                                    <Link
                                        href={channelsPage().url}
                                        className="inline-flex h-8 items-center gap-1 rounded-full border border-white/10 bg-panel px-3 text-xs font-semibold text-foreground outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-foreground"
                                    >
                                        Set up slots
                                        <ArrowRight className="size-3.5" />
                                    </Link>
                                </span>
                            )}
                        </motion.li>
                    );
                })}
            </motion.ul>
            <p className="text-[13px] text-pretty text-muted-foreground">
                Each channel takes the next free slot of its own queue. The
                times are held when you add the post, so they can shift if
                someone else fills a slot first.
            </p>
        </div>
    );
}
