import { Link } from '@inertiajs/react';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { CalendarDays, Download, ExternalLink, X } from 'lucide-react';
import { motion } from 'motion/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { platformName } from '@/components/zen/platform-icon';
import {
    PostRequestError,
    errorMessage,
    isAbort,
    request,
} from '@/features/posts/api';
import { ChannelAvatar } from '@/features/posts/post-bits';
import { spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { csv, post as postRoute } from '@/routes/insights';
import { edit } from '@/routes/posts';
import { exact, instantLabel, meaning, short } from './format';
import { MetricNote } from './metric-note';
import { TrendChart } from './trend-chart';
import type {
    InsightsChannel,
    InsightsPostDetail,
    PostMetricKey,
} from './types';

type Props = {
    /** The published post (target) to show; null = closed. */
    postId: string | null;
    onClose: () => void;
    channels: Map<string, InsightsChannel>;
    timezone: string;
    workspace: string;
    canExport: boolean;
};

const METRICS: { key: PostMetricKey; label: string }[] = [
    { key: 'impressions', label: 'Impressions' },
    { key: 'reach', label: 'Reach' },
    { key: 'engagement', label: 'Engagement' },
    { key: 'clicks', label: 'Clicks' },
    { key: 'video_views', label: 'Video views' },
];

const partLabel = (key: string) =>
    key.charAt(0).toUpperCase() + key.slice(1).replaceAll('_', ' ');

type State =
    | { status: 'loading' }
    | { status: 'error'; message: string }
    | { status: 'ready'; post: InsightsPostDetail };

function Detail({
    post,
    channel,
    workspace: _workspace,
    canExport,
}: {
    post: InsightsPostDetail;
    channel: InsightsChannel | undefined;
    workspace: string;
    canExport: boolean;
}) {
    const shown = METRICS.filter(
        ({ key }) => key !== 'video_views' || post.metrics.video_views !== null,
    );
    const [metric, setMetric] = useState<PostMetricKey>(
        () =>
            shown.find(({ key }) => post.metrics[key] !== null)?.key ??
            'impressions',
    );

    const label = METRICS.find(({ key }) => key === metric)?.label ?? metric;
    const what = meaning(channel, metric);
    const parts = Object.entries(post.breakdown).filter(
        ([, value]) => typeof value === 'number',
    );

    return (
        <div className="grid grid-cols-[minmax(0,1fr)] gap-6">
            <p className="text-[15px] whitespace-pre-line">
                {post.text || 'No caption'}
            </p>

            <div className="flex flex-wrap gap-2">
                {post.permalink && (
                    <Button asChild variant="secondary" size="sm">
                        <a
                            href={post.permalink}
                            target="_blank"
                            rel="noreferrer noopener"
                            data-test="post-drawer-permalink"
                        >
                            <ExternalLink />
                            Open on {platformName(post.platform)}
                        </a>
                    </Button>
                )}
                <Button asChild variant="secondary" size="sm">
                    <Link
                        href={
                            edit({
                                post: post.post_id,
                            }).url
                        }
                        data-test="post-drawer-plan"
                    >
                        <CalendarDays />
                        Open in Plan
                    </Link>
                </Button>
                {canExport && (
                    <Button asChild variant="secondary" size="sm">
                        <a
                            href={
                                csv({
                                    query: { report: 'post', post: post.id },
                                }).url
                            }
                            download
                        >
                            <Download />
                            Export CSV
                        </a>
                    </Button>
                )}
            </div>

            <div
                role="group"
                aria-label="Metrics"
                className="grid grid-cols-[repeat(2,minmax(0,1fr))] gap-1"
            >
                {shown.map(({ key, label: name }) => {
                    const value = post.metrics[key];
                    const active = metric === key;

                    return (
                        <button
                            key={key}
                            type="button"
                            aria-pressed={active}
                            onClick={() => setMetric(key)}
                            data-test={`post-metric-${key}`}
                            className={cn(
                                'flex min-w-0 flex-col items-start gap-1 rounded-2xl border px-3.5 py-3 text-left outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                active
                                    ? 'border-insights/40 bg-insights/[0.07]'
                                    : 'border-transparent hover:bg-white/[0.04]',
                            )}
                        >
                            <span
                                className={cn(
                                    'text-sm font-semibold',
                                    active
                                        ? 'text-foreground'
                                        : 'text-muted-foreground',
                                )}
                            >
                                {name}
                            </span>
                            <span
                                title={
                                    value === null ? undefined : exact(value)
                                }
                                className={cn(
                                    'font-display text-3xl leading-none font-extrabold tracking-[-0.03em]',
                                    value === null &&
                                        'text-muted-foreground/60',
                                )}
                            >
                                {short(value)}
                            </span>
                            {value === null ? (
                                <span className="text-xs text-muted-foreground">
                                    {post.synced_at
                                        ? (channel?.notes[
                                              key as keyof InsightsChannel['notes']
                                          ] ?? 'Not reported')
                                        : 'Not synced yet'}
                                </span>
                            ) : (
                                <MetricNote note={meaning(channel, key)} />
                            )}
                        </button>
                    );
                })}
            </div>

            <section className="grid grid-cols-[minmax(0,1fr)] gap-3">
                <div className="grid gap-1">
                    <h3 className="font-display text-lg font-extrabold tracking-[-0.02em]">
                        {label} over time
                        {what && (
                            <span className="ml-2 font-sans text-sm font-medium tracking-normal text-muted-foreground">
                                {what}
                            </span>
                        )}
                    </h3>
                    <p className="text-xs text-muted-foreground">
                        The total since the post went out, as it stood on each
                        day it was read.
                    </p>
                </div>
                {post.daily.length > 0 ? (
                    <TrendChart
                        label={label}
                        per="by day"
                        showPosts={false}
                        points={post.daily.map((day) => ({
                            date: day.date,
                            value: day[metric],
                            posts: 0,
                        }))}
                    />
                ) : (
                    <p className="text-[15px] text-muted-foreground">
                        No daily numbers yet. A day is stored with every sync.
                    </p>
                )}
            </section>

            {parts.length > 0 && (
                <section className="grid grid-cols-[minmax(0,1fr)] gap-2">
                    <h3 className="font-display text-lg font-extrabold tracking-[-0.02em]">
                        Breakdown
                    </h3>
                    <dl className="grid grid-cols-[repeat(2,minmax(0,1fr))] gap-x-6">
                        {parts.map(([key, value]) => (
                            <div
                                key={key}
                                className="flex items-baseline justify-between gap-3 border-t border-white/[0.06] py-2.5"
                            >
                                <dt className="truncate text-sm text-muted-foreground">
                                    {partLabel(key)}
                                </dt>
                                <dd className="font-mono text-sm tabular-nums">
                                    {exact(value)}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </section>
            )}
        </div>
    );
}

/**
 * One published post, opened from the Posts view: its numbers over time,
 * the breakdown, and the way to the post on the platform and in Plan.
 */
export function PostDrawer({
    postId,
    onClose,
    channels,
    timezone,
    workspace,
    canExport,
}: Props) {
    const [state, setState] = useState<State>({ status: 'loading' });

    useEffect(() => {
        if (!postId || !workspace) {
            return;
        }

        const controller = new AbortController();

        setState({ status: 'loading' });

        request<{ post: InsightsPostDetail }>(
            postRoute({ target: postId }),
            undefined,
            controller.signal,
        )
            .then(({ post }) => setState({ status: 'ready', post }))
            .catch((error: unknown) => {
                if (isAbort(error)) {
                    return;
                }

                // A plan limit answers with a problem document: its sentence is in `detail`.
                const detail =
                    error instanceof PostRequestError && error.status === 402
                        ? (error.body as { detail?: string } | null)?.detail
                        : undefined;

                setState({
                    status: 'error',
                    message: detail ?? errorMessage(error),
                });
            });

        return () => controller.abort();
    }, [postId, workspace]);

    const post = state.status === 'ready' ? state.post : null;
    const channel = post ? channels.get(post.channel_id) : undefined;

    return (
        <DialogPrimitive.Root
            open={postId !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <DialogPortal>
                <DialogOverlay />
                <DialogPrimitive.Content asChild>
                    <motion.div
                        initial={{ x: 48, opacity: 0 }}
                        animate={{ x: 0, opacity: 1 }}
                        transition={spring}
                        data-test="post-drawer"
                        className="fixed inset-y-0 right-0 z-50 grid w-full max-w-xl grid-cols-[minmax(0,1fr)] content-start gap-6 overflow-y-auto border-l border-white/10 bg-panel p-5 shadow-2xl outline-none sm:p-7"
                    >
                        <div className="flex items-start gap-3">
                            {post && channel ? (
                                <ChannelAvatar channel={channel} />
                            ) : null}
                            <div className="min-w-0 flex-1">
                                <DialogTitle className="truncate text-xl">
                                    {post
                                        ? (channel?.name ??
                                          platformName(post.platform))
                                        : 'Post'}
                                </DialogTitle>
                                <DialogDescription className="truncate text-sm">
                                    {post
                                        ? `${platformName(post.platform)} · published ${instantLabel(post.published_at, timezone)}`
                                        : 'How this post did'}
                                </DialogDescription>
                            </div>
                            <DialogPrimitive.Close className="grid size-10 shrink-0 place-items-center rounded-full text-muted-foreground outline-none hover:bg-white/5 hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground">
                                <X className="size-4" />
                                <span className="sr-only">Close</span>
                            </DialogPrimitive.Close>
                        </div>

                        {state.status === 'loading' && (
                            <p
                                role="status"
                                className="flex items-center gap-3 text-[15px] text-muted-foreground"
                            >
                                <Spinner />
                                Reading the numbers…
                            </p>
                        )}

                        {state.status === 'error' && (
                            <p role="alert" className="text-[15px] text-bad">
                                {state.message}
                            </p>
                        )}

                        {post && (
                            <Detail
                                key={post.id}
                                post={post}
                                channel={channel}
                                workspace={workspace}
                                canExport={canExport}
                            />
                        )}
                    </motion.div>
                </DialogPrimitive.Content>
            </DialogPortal>
        </DialogPrimitive.Root>
    );
}
