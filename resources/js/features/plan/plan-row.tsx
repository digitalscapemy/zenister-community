import { Link } from '@inertiajs/react';
import {
    CircleAlert,
    CirclePause,
    ExternalLink,
    Eye,
    Layers,
    Pencil,
    RotateCw,
} from 'lucide-react';
import { motion } from 'motion/react';
import { Button } from '@/components/ui/button';
import {
    AfterPublishList,
    HoldUpgradeLink,
    afterPublishOf,
} from '@/features/posts/after-publish-status';
import { PostMenu } from '@/features/posts/post-actions';
import type { PostActions } from '@/features/posts/post-actions';
import {
    ChannelStack,
    hasArt,
    PostArt,
    PostStatusChip,
    RepeatMark,
} from '@/features/posts/post-bits';
import { problemsOf } from '@/features/posts/status';
import { excerpt } from '@/features/posts/text';
import { timeOf } from '@/features/posts/time';
import { fadeUp, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { edit as editPost } from '@/routes/posts';
import type { Post } from '@/types';

type Props = {
    post: Post;
    workspace: string;
    timezone: string;
    actions: PostActions;
    /** The day the post sits on; `first` marks the first post of that day in the list. */
    day?: { label: string; first: boolean };
};

/** The clock time a post is planned for or went out at, in the workspace's timezone. */
function clock(post: Post, timezone: string): string | null {
    const instant = post.scheduled_at ?? post.published_at;

    return instant ? timeOf(instant, timezone) : null;
}

/** One post in a Plan list: when, what, where to, how it is doing, and what you can do. */
export function PlanRow({ post, workspace, timezone, actions, day }: Props) {
    const time = clock(post, timezone);
    const art = hasArt(post);
    const problems = problemsOf(post);
    const text = excerpt(post.text, 220);
    const href = editPost({ post: post.id }).url;
    const links = post.targets.filter((target) => target.permalink);
    const followUps = afterPublishOf(post);
    const followUpsFailed = followUps.filter(
        ({ run }) => run.status === 'failed',
    ).length;
    const followUpsOpen = followUps.filter(
        ({ run }) => run.status === 'waiting' || run.status === 'running',
    ).length;

    return (
        <motion.li
            layout
            variants={fadeUp}
            initial="hidden"
            animate="show"
            exit={{ opacity: 0, scale: 0.98, transition: { duration: 0.15 } }}
            transition={spring}
            data-test="plan-row"
            data-post={post.id}
            data-status={post.status}
            className={cn(
                '@container rounded-[20px] border border-white/10 bg-panel/85 p-3.5 backdrop-blur-xl sm:p-4',
                post.status === 'failed' && 'border-bad/40',
                (post.held ||
                    post.status === 'partial' ||
                    followUpsFailed > 0) &&
                    'border-warn/40',
                actions.busy === post.id && 'opacity-60',
            )}
        >
            {/* Sized by the row's own width (it can sit in a half-width column on Plan). */}
            <div
                className={cn(
                    'grid grid-cols-[auto_minmax(0,1fr)] items-start gap-x-3.5 gap-y-3 @2xl:items-center @2xl:gap-x-4',
                    art
                        ? '@2xl:grid-cols-[6.25rem_auto_minmax(0,1fr)_auto]'
                        : '@2xl:grid-cols-[6.25rem_minmax(0,1fr)_auto]',
                )}
            >
                <div className="col-span-2 flex flex-wrap items-center gap-2.5 @2xl:col-span-1 @2xl:flex-col @2xl:items-start @2xl:gap-1.5">
                    {day && (
                        <span
                            data-test="plan-row-day"
                            className={cn(
                                'text-xs font-semibold tracking-[0.08em] uppercase',
                                day.first
                                    ? 'text-plan'
                                    : 'text-muted-foreground',
                            )}
                        >
                            {day.label}
                        </span>
                    )}
                    <span
                        className={cn(
                            'font-mono text-xl leading-none font-medium tracking-tight',
                            !time && 'text-sm text-muted-foreground',
                        )}
                    >
                        {time ?? 'No time'}
                    </span>
                    <PostStatusChip post={post} size="sm" />
                </div>

                <PostArt post={post} className="h-[70px] w-14" />

                <div
                    className={cn(
                        'min-w-0',
                        !art && 'col-span-2 @2xl:col-span-1',
                    )}
                >
                    <p
                        className={cn(
                            'line-clamp-2 text-base leading-snug font-medium text-pretty break-words',
                            !text && 'text-muted-foreground',
                        )}
                    >
                        {text || 'No text yet'}
                    </p>
                    <div className="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1.5 text-[13px] text-muted-foreground">
                        <span className="inline-flex items-center gap-1.5">
                            <ChannelStack targets={post.targets} />
                            {post.targets.length > 0 && (
                                <span>
                                    {post.targets.length === 1
                                        ? post.targets[0].channel.name
                                        : `${post.targets.length} channels`}
                                </span>
                            )}
                        </span>
                        {post.chain.length > 0 && (
                            <span className="inline-flex items-center gap-1 before:mr-1 before:content-['·']">
                                <Layers className="size-3.5" />
                                Thread of {post.chain.length + 1}
                            </span>
                        )}
                        <RepeatMark series={post.series} label />
                        {post.author && (
                            <span className="before:mr-2 before:content-['·']">
                                by {post.author.name}
                            </span>
                        )}
                    </div>
                </div>

                <div className="col-span-2 flex items-center gap-2 @2xl:col-span-1 @2xl:justify-end">
                    <Button asChild size="sm" variant="secondary">
                        <Link href={href} data-test="plan-row-edit">
                            {post.can.update ? <Pencil /> : <Eye />}
                            {post.can.update ? 'Edit' : 'Open'}
                        </Link>
                    </Button>
                    {links.length === 1 && (
                        <Button asChild size="sm" variant="ghost">
                            <a
                                href={links[0].permalink ?? undefined}
                                target="_blank"
                                rel="noreferrer noopener"
                            >
                                <ExternalLink />
                                View
                            </a>
                        </Button>
                    )}
                    <PostMenu
                        post={post}
                        actions={actions}
                        className="ml-auto @2xl:ml-0"
                    />
                </div>
            </div>

            {problems.length > 0 && (
                <ul className="mt-3.5 grid gap-2" data-test="plan-row-problems">
                    {problems.map(({ target, kind, message }) => (
                        <li
                            key={target.id}
                            className={cn(
                                'flex flex-wrap items-center gap-x-3 gap-y-2 rounded-2xl border px-3.5 py-2.5 text-sm',
                                kind === 'failed'
                                    ? 'border-bad/30 bg-bad/10 text-bad'
                                    : 'border-warn/30 bg-warn/10 text-warn',
                            )}
                        >
                            {kind === 'failed' ? (
                                <CircleAlert className="size-4 shrink-0" />
                            ) : kind === 'held' ? (
                                <CirclePause className="size-4 shrink-0" />
                            ) : (
                                <RotateCw className="size-4 shrink-0" />
                            )}
                            <span className="min-w-0 flex-1 basis-52 font-medium text-pretty">
                                <span className="font-semibold">
                                    {kind === 'failed'
                                        ? 'Failed'
                                        : kind === 'held'
                                          ? 'On hold'
                                          : 'Retrying'}
                                    {': '}
                                </span>
                                {message}
                            </span>
                            <HoldUpgradeLink
                                target={target}
                                workspace={workspace}
                            />
                            {target.can.retry && (
                                <Button
                                    size="sm"
                                    variant="secondary"
                                    data-test="plan-row-retry"
                                    disabled={actions.busy === post.id}
                                    onClick={() => actions.retry(post, target)}
                                >
                                    <RotateCw />
                                    Retry
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {followUps.length > 0 && (
                // Open from the start when something needs a person (the key makes that stick).
                <details
                    key={followUpsFailed > 0 ? 'failed' : 'fine'}
                    data-test="plan-row-after-publish"
                    open={followUpsFailed > 0 || undefined}
                    className="mt-3.5 rounded-2xl border border-white/10 px-3.5 py-2.5"
                >
                    <summary
                        className={cn(
                            'cursor-pointer rounded text-sm font-semibold outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                            followUpsFailed > 0
                                ? 'text-bad'
                                : 'text-muted-foreground',
                        )}
                    >
                        After publishing:{' '}
                        {followUpsFailed > 0
                            ? `${followUpsFailed} failed`
                            : followUpsOpen > 0
                              ? `${followUpsOpen} still to come`
                              : 'all done'}
                    </summary>
                    <div className="mt-2.5 grid grid-cols-[minmax(0,1fr)] gap-1.5">
                        {post.targets.map((target) => (
                            <AfterPublishList
                                key={target.id}
                                target={target}
                                timezone={timezone}
                                busy={actions.busy === post.id}
                                showChannel={post.targets.length > 1}
                                onRetry={(of, outcome) =>
                                    actions.retryAfterPublish(post, of, outcome)
                                }
                            />
                        ))}
                    </div>
                </details>
            )}
        </motion.li>
    );
}
