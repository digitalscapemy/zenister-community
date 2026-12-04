import {
    Check,
    CircleAlert,
    ExternalLink,
    PenLine,
    TriangleAlert,
} from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { Button } from '@/components/ui/button';
import { AfterPublish } from '@/features/composer/after-publish';
import {
    ChannelOptions,
    isOptionIssue,
} from '@/features/composer/channel-options';
import { countersFor, issuesOf } from '@/features/composer/draft';
import type { Draft, TargetDraft } from '@/features/composer/draft';
import { ChannelAvatar, TargetStatusChip } from '@/features/posts/post-bits';
import { ease, fadeUp, stagger } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { channels as channelsRoute } from '@/routes';
import type { ComposerChannel, Post, PostIssue, PostValidation } from '@/types';

type Props = {
    workspace: string;
    channels: ComposerChannel[];
    draft: Draft;
    onChange: (draft: Draft) => void;
    post: Post | null;
    validation: PostValidation | null;
    disabled: boolean;
    /** Whether this member may set what happens after the post is published (editors and admins). */
    canAfterPublish: boolean;
};

/** Why a channel cannot be picked, in words; null when it can. */
function blocked(channel: ComposerChannel): string | null {
    if (channel.can_publish) {
        return null;
    }

    if (channel.status === 'reconnect_required') {
        return 'Needs to be reconnected on Channels before it can take posts.';
    }

    return `Publishing to ${channel.platform_name} is not open yet.`;
}

function summary(channel: ComposerChannel, issues: PostIssue[]): string {
    const errors = issues.filter((issue) => issue.severity === 'error').length;
    const base = channel.handle ?? channel.platform_name;

    if (errors > 0) {
        return `${base} · ${errors} ${errors === 1 ? 'issue' : 'issues'} to fix`;
    }

    if (channel.status === 'paused') {
        return `${base} · Paused: posts wait until it is resumed`;
    }

    return base;
}

/** Step 2: where the post goes, and what each channel says differently. */
export function ChannelsStep({
    workspace,
    channels,
    draft,
    onChange,
    post,
    validation,
    disabled,
    canAfterPublish,
}: Props) {
    const picked = (id: string) =>
        draft.targets.find((target) => target.channel_id === id);

    const toggle = (channel: ComposerChannel) => {
        onChange({
            ...draft,
            targets: picked(channel.id)
                ? draft.targets.filter(
                      (target) => target.channel_id !== channel.id,
                  )
                : [
                      ...draft.targets,
                      {
                          channel_id: channel.id,
                          text: null,
                          media: null,
                          options: {},
                          post_type: null,
                          scheduled_at: null,
                      },
                  ],
        });
    };

    const setTarget = (id: string, change: Partial<TargetDraft>) =>
        onChange({
            ...draft,
            targets: draft.targets.map((target) =>
                target.channel_id === id ? { ...target, ...change } : target,
            ),
        });

    const sent = (post?.targets ?? []).filter(
        (target) =>
            target.status === 'published' || target.status === 'removed',
    );
    const general = issuesOf(validation, null).filter(
        (issue) => issue.field === 'targets',
    );

    if (channels.length === 0) {
        return (
            <div
                data-test="composer-no-channels"
                className="grid gap-3 rounded-2xl border border-dashed border-white/15 p-5"
            >
                <h3 className="font-display text-xl font-extrabold tracking-[-0.02em]">
                    No channels yet
                </h3>
                <p className="text-[15px] text-pretty text-muted-foreground">
                    Connect a channel to send this post somewhere. Until then it
                    is kept as a draft.
                </p>
                <Button
                    asChild
                    variant="secondary"
                    className="justify-self-start"
                >
                    <a
                        href={channelsRoute().url}
                        target="_blank"
                        rel="noreferrer"
                    >
                        Connect a channel
                        <ExternalLink />
                    </a>
                </Button>
            </div>
        );
    }

    return (
        <div
            id="composer-channels"
            tabIndex={-1}
            className="grid gap-3 outline-none"
        >
            {general.map((issue) => (
                <p
                    key={issue.code}
                    className="flex items-start gap-1.5 text-sm font-medium text-bad"
                >
                    <CircleAlert className="mt-0.5 size-4 shrink-0" />
                    {issue.message}
                </p>
            ))}

            <motion.ul
                variants={stagger}
                initial="hidden"
                animate="show"
                className="grid gap-2.5"
            >
                {channels.map((channel) => {
                    const target = picked(channel.id);
                    const reason = blocked(channel);
                    const issues = target
                        ? issuesOf(validation, channel.id)
                        : [];
                    const errors = issues.some(
                        (issue) => issue.severity === 'error',
                    );
                    // Issues about an option are shown at its control instead.
                    const listed = issues.filter(
                        (issue) => !isOptionIssue(issue, channel),
                    );
                    const own = target !== undefined && target.text !== null;
                    const counter = target
                        ? countersFor(
                              target.text ?? draft.text,
                              [channel],
                              draft,
                              validation,
                              false,
                          )[0]
                        : undefined;

                    return (
                        <motion.li
                            key={channel.id}
                            variants={fadeUp}
                            id={`channel-${channel.id}`}
                            tabIndex={-1}
                            data-test="composer-channel"
                            data-picked={target !== undefined}
                            className={cn(
                                'rounded-2xl border bg-panel-2 outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                target ? 'border-plan' : 'border-white/10',
                                target && errors && 'border-bad',
                                reason && !target && 'opacity-60',
                            )}
                        >
                            <button
                                type="button"
                                role="checkbox"
                                aria-checked={target !== undefined}
                                disabled={
                                    disabled || (reason !== null && !target)
                                }
                                onClick={() => toggle(channel)}
                                className="grid w-full grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-3 rounded-2xl px-3.5 py-3 text-left outline-none focus-visible:ring-2 focus-visible:ring-foreground disabled:cursor-not-allowed"
                            >
                                <ChannelAvatar channel={channel} />
                                <span className="min-w-0">
                                    <span className="block truncate text-base font-semibold">
                                        {channel.name}
                                    </span>
                                    <span
                                        className={cn(
                                            'block text-[13px] text-pretty text-muted-foreground',
                                            target && errors && 'text-bad',
                                        )}
                                    >
                                        {reason ?? summary(channel, issues)}
                                    </span>
                                </span>
                                <span
                                    aria-hidden
                                    className={cn(
                                        'grid size-6 place-items-center rounded-full border-[1.5px]',
                                        target
                                            ? 'border-plan bg-plan text-primary-foreground'
                                            : 'border-[#4a4d58]',
                                    )}
                                >
                                    {target && (
                                        <Check
                                            className="size-3.5"
                                            strokeWidth={3}
                                        />
                                    )}
                                </span>
                            </button>

                            <AnimatePresence initial={false}>
                                {target && (
                                    <motion.div
                                        initial={{ opacity: 0, height: 0 }}
                                        animate={{
                                            opacity: 1,
                                            height: 'auto',
                                            transition: ease,
                                        }}
                                        exit={{
                                            opacity: 0,
                                            height: 0,
                                            transition: { duration: 0.12 },
                                        }}
                                        className="overflow-hidden"
                                    >
                                        <div className="grid gap-2.5 border-t border-white/10 px-3.5 py-3">
                                            {listed.length > 0 && (
                                                <ul className="grid gap-1">
                                                    {listed.map((issue) => (
                                                        <li
                                                            key={`${issue.code}-${issue.field}`}
                                                            className={cn(
                                                                'flex items-start gap-1.5 text-sm font-medium',
                                                                issue.severity ===
                                                                    'error'
                                                                    ? 'text-bad'
                                                                    : 'text-warn',
                                                            )}
                                                        >
                                                            {issue.severity ===
                                                            'error' ? (
                                                                <CircleAlert className="mt-0.5 size-4 shrink-0" />
                                                            ) : (
                                                                <TriangleAlert className="mt-0.5 size-4 shrink-0" />
                                                            )}
                                                            <span className="text-pretty">
                                                                {issue.message}
                                                            </span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            )}

                                            {own ? (
                                                <div className="grid gap-2">
                                                    <label
                                                        htmlFor={`channel-text-${channel.id}`}
                                                        className="text-sm font-semibold"
                                                    >
                                                        Text for {channel.name}
                                                    </label>
                                                    <textarea
                                                        id={`channel-text-${channel.id}`}
                                                        data-test="channel-text"
                                                        rows={4}
                                                        disabled={disabled}
                                                        value={
                                                            target.text ?? ''
                                                        }
                                                        onChange={(event) =>
                                                            setTarget(
                                                                channel.id,
                                                                {
                                                                    text: event
                                                                        .target
                                                                        .value,
                                                                },
                                                            )
                                                        }
                                                        aria-invalid={
                                                            (counter?.over ??
                                                                0) > 0
                                                        }
                                                        className="w-full resize-y rounded-xl border border-white/10 bg-panel px-3 py-2.5 text-[15px] leading-relaxed outline-none focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 disabled:opacity-60 aria-invalid:border-bad"
                                                    />
                                                </div>
                                            ) : null}

                                            <div className="flex flex-wrap items-center gap-2">
                                                {counter && (
                                                    <span
                                                        data-test="channel-counter"
                                                        className={cn(
                                                            'mr-auto flex items-center gap-1.5 font-mono text-xs',
                                                            counter.over > 0
                                                                ? 'font-medium text-bad'
                                                                : 'text-muted-foreground',
                                                        )}
                                                    >
                                                        {counter.over > 0 && (
                                                            <TriangleAlert className="size-3.5" />
                                                        )}
                                                        {counter.used}
                                                        {counter.max !== null &&
                                                            ` / ${counter.max}`}
                                                        {counter.over > 0 &&
                                                            ` (${counter.over} over)`}
                                                    </span>
                                                )}
                                                {!disabled && (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="ghost"
                                                        data-test="channel-own-text"
                                                        onClick={() =>
                                                            setTarget(
                                                                channel.id,
                                                                {
                                                                    text: own
                                                                        ? null
                                                                        : draft.text,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        <PenLine />
                                                        {own
                                                            ? 'Use the main text'
                                                            : 'Write different text here'}
                                                    </Button>
                                                )}
                                            </div>

                                            <ChannelOptions
                                                workspace={workspace}
                                                channel={channel}
                                                target={target}
                                                issues={issues}
                                                disabled={disabled}
                                                onChange={(change) =>
                                                    setTarget(
                                                        channel.id,
                                                        change,
                                                    )
                                                }
                                            />
                                        </div>
                                    </motion.div>
                                )}
                            </AnimatePresence>
                        </motion.li>
                    );
                })}
            </motion.ul>

            {sent.length > 0 && (
                <div className="grid gap-2">
                    <h3 className="text-sm font-semibold text-muted-foreground">
                        Already out
                    </h3>
                    <ul className="grid gap-2">
                        {sent.map((target) => (
                            <li
                                key={target.id}
                                className="flex flex-wrap items-center gap-3 rounded-2xl border border-white/10 px-3.5 py-2.5"
                            >
                                <ChannelAvatar
                                    channel={target.channel}
                                    size="sm"
                                />
                                <span className="min-w-0 flex-1 truncate text-[15px] font-medium">
                                    {target.channel.name}
                                </span>
                                <TargetStatusChip target={target} size="sm" />
                                {target.permalink && (
                                    <a
                                        href={target.permalink}
                                        target="_blank"
                                        rel="noreferrer noopener"
                                        className="inline-flex items-center gap-1 text-sm font-semibold underline underline-offset-4 outline-none focus-visible:ring-2 focus-visible:ring-foreground"
                                    >
                                        View
                                        <ExternalLink className="size-3.5" />
                                    </a>
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <AfterPublish
                channels={channels.filter(
                    (channel) => picked(channel.id) !== undefined,
                )}
                value={draft.after_publish}
                onChange={(after_publish) =>
                    onChange({ ...draft, after_publish })
                }
                disabled={disabled}
                allowed={canAfterPublish}
            />
        </div>
    );
}
