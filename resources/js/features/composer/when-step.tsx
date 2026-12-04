import {
    ArrowRight,
    CalendarClock,
    Check,
    CircleAlert,
    CircleCheck,
    CirclePause,
    ExternalLink,
    FileOutput,
    ListOrdered,
    RotateCw,
    Send,
    TriangleAlert,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { PlatformIcon } from '@/components/zen/platform-icon';
import { QueuePreviewList } from '@/features/composer/queue-preview';
import type { QueuePreviewState } from '@/features/composer/queue-preview';
import { RepeatControl } from '@/features/composer/repeat-control';
import type { RepeatValue } from '@/features/composer/repeat-control';
import { QueueRepeat, SeriesPanel } from '@/features/composer/series-panel';
import type { Acting } from '@/features/composer/use-composer';
import {
    AfterPublishList,
    HoldUpgradeLink,
} from '@/features/posts/after-publish-status';
import { ChannelAvatar, TargetStatusChip } from '@/features/posts/post-bits';
import { ScheduleFields } from '@/features/posts/schedule-fields';
import type { ScheduleValue } from '@/features/posts/schedule-fields';
import { describeWall, todayKey, wallTime } from '@/features/posts/time';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { show as billing } from '@/routes/billing';
import type {
    ComposerChannel,
    ComposerData,
    Post,
    PostAfterPublishRun,
    PostIssue,
    PostTarget,
    PostValidation,
} from '@/types';

export type WhenMode = 'at' | 'queue' | 'now';

/**
 * The channels of a post with how each is doing; failed ones say why and
 * can be retried. Under a channel that went out: how its first comment,
 * repost and delete later went.
 */
export function TargetList({
    post,
    timezone,
    workspace,
    busy,
    onRetry,
    onRetryAfterPublish,
}: {
    post: Post;
    timezone: string;
    workspace: string;
    busy: boolean;
    onRetry: (target: PostTarget) => void;
    onRetryAfterPublish: (target: PostTarget, run: PostAfterPublishRun) => void;
}) {
    const today = todayKey(timezone);

    return (
        <ul className="grid gap-2" data-test="composer-targets">
            {post.targets.map((target) => {
                const instant = target.published_at ?? target.scheduled_at;
                const message = target.held
                    ? target.hold?.message
                    : target.status === 'failed' || target.status === 'retrying'
                      ? (target.error?.message ??
                        `${target.channel.name} did not accept this post.`)
                      : null;

                return (
                    <li
                        key={target.id}
                        data-test="composer-target"
                        data-status={target.status}
                        className={cn(
                            'grid grid-cols-[minmax(0,1fr)] gap-2 rounded-2xl border border-white/10 bg-panel-2 px-3.5 py-3',
                            target.status === 'failed' && 'border-bad/40',
                            (target.held || target.status === 'retrying') &&
                                'border-warn/40',
                        )}
                    >
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                            <ChannelAvatar channel={target.channel} size="sm" />
                            <span className="min-w-0 flex-1 basis-28">
                                <span className="block truncate text-[15px] font-semibold">
                                    {target.channel.name}
                                </span>
                                {instant && (
                                    <span className="block font-mono text-xs text-muted-foreground">
                                        {describeWall(
                                            wallTime(instant, timezone),
                                            today,
                                        )}
                                    </span>
                                )}
                            </span>
                            <TargetStatusChip target={target} size="sm" />
                            {target.permalink && (
                                <a
                                    href={target.permalink}
                                    target="_blank"
                                    rel="noreferrer noopener"
                                    className="inline-flex h-10 items-center gap-1 text-sm font-semibold underline underline-offset-4 outline-none focus-visible:ring-2 focus-visible:ring-foreground"
                                >
                                    View
                                    <ExternalLink className="size-3.5" />
                                </a>
                            )}
                        </div>
                        {message && (
                            <div
                                className={cn(
                                    'flex flex-wrap items-center gap-x-3 gap-y-2 text-sm font-medium',
                                    target.status === 'failed'
                                        ? 'text-bad'
                                        : 'text-warn',
                                )}
                            >
                                {target.held ? (
                                    <CirclePause className="size-4 shrink-0" />
                                ) : (
                                    <CircleAlert className="size-4 shrink-0" />
                                )}
                                <span className="min-w-0 flex-1 basis-40 text-pretty">
                                    {message}
                                </span>
                                <HoldUpgradeLink
                                    target={target}
                                    workspace={workspace}
                                />
                                {target.can.retry && (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        data-test="target-retry"
                                        disabled={busy}
                                        onClick={() => onRetry(target)}
                                    >
                                        <RotateCw />
                                        Retry
                                    </Button>
                                )}
                            </div>
                        )}
                        {target.error?.platform_message &&
                            target.status === 'failed' && (
                                <details className="text-xs text-muted-foreground">
                                    <summary className="cursor-pointer rounded outline-none focus-visible:ring-2 focus-visible:ring-foreground">
                                        Details
                                    </summary>
                                    <p className="mt-1 font-mono break-words">
                                        {target.error.platform_message}
                                    </p>
                                </details>
                            )}
                        <AfterPublishList
                            target={target}
                            timezone={timezone}
                            busy={busy}
                            onRetry={onRetryAfterPublish}
                        />
                    </li>
                );
            })}
        </ul>
    );
}

/** Everything that does not fit, per channel, each with a way to its field. */
export function IssueList({
    validation,
    channels,
    onJump,
}: {
    validation: PostValidation;
    channels: ComposerChannel[];
    onJump: (issue: PostIssue) => void;
}) {
    const groups = new Map<string, PostIssue[]>();

    for (const issue of validation.issues) {
        const key = issue.channel_id ?? '';

        groups.set(key, [...(groups.get(key) ?? []), issue]);
    }

    return (
        <ul className="grid gap-2.5" data-test="composer-issues">
            {[...groups.entries()].map(([channelId, issues]) => {
                const channel = channels.find((item) => item.id === channelId);

                return (
                    <li
                        key={channelId || 'post'}
                        className="rounded-2xl border border-white/10 bg-panel-2 p-3"
                    >
                        <p className="flex items-center gap-2 text-sm font-semibold">
                            {channel && (
                                <PlatformIcon
                                    platform={channel.platform}
                                    size="sm"
                                />
                            )}
                            {channel?.name ?? 'The whole post'}
                        </p>
                        <ul className="mt-2 grid gap-2">
                            {issues.map((issue) => (
                                <li
                                    key={`${issue.code}-${issue.field}`}
                                    data-test="composer-issue"
                                    data-code={issue.code}
                                    className="flex flex-wrap items-start gap-x-2 gap-y-1.5"
                                >
                                    {issue.severity === 'error' ? (
                                        <CircleAlert className="mt-0.5 size-4 shrink-0 text-bad" />
                                    ) : (
                                        <TriangleAlert className="mt-0.5 size-4 shrink-0 text-warn" />
                                    )}
                                    <span
                                        className={cn(
                                            'min-w-0 flex-1 basis-44 text-sm font-medium text-pretty',
                                            issue.severity === 'error'
                                                ? 'text-bad'
                                                : 'text-warn',
                                        )}
                                    >
                                        <span className="sr-only">
                                            {issue.severity === 'error'
                                                ? 'Must fix: '
                                                : 'Warning: '}
                                        </span>
                                        {issue.message}
                                    </span>
                                    <button
                                        type="button"
                                        data-test="issue-jump"
                                        onClick={() => onJump(issue)}
                                        className="inline-flex h-8 shrink-0 items-center gap-1 rounded-full border border-white/10 bg-panel px-3 text-xs font-semibold outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-foreground"
                                    >
                                        Show me
                                        <ArrowRight className="size-3.5" />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </li>
                );
            })}
        </ul>
    );
}

function Option({
    icon: Icon,
    title,
    description,
    checked,
    disabled,
    onSelect,
    test,
    children,
}: {
    icon: LucideIcon;
    title: string;
    description: string;
    checked: boolean;
    disabled: boolean;
    onSelect: () => void;
    test: string;
    children?: ReactNode;
}) {
    return (
        <div
            className={cn(
                'rounded-2xl border bg-panel-2',
                checked ? 'border-plan' : 'border-white/10',
            )}
        >
            <button
                type="button"
                role="radio"
                aria-checked={checked}
                data-test={test}
                disabled={disabled}
                onClick={onSelect}
                className="grid w-full grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-3 rounded-2xl px-3.5 py-3 text-left outline-none focus-visible:ring-2 focus-visible:ring-foreground disabled:opacity-60"
            >
                <span className="grid size-10 place-items-center rounded-full bg-white/10">
                    <Icon className="size-4.5" />
                </span>
                <span className="min-w-0">
                    <span className="block text-base font-semibold">
                        {title}
                    </span>
                    <span className="block text-[13px] text-pretty text-muted-foreground">
                        {description}
                    </span>
                </span>
                <span
                    aria-hidden
                    className={cn(
                        'grid size-6 place-items-center rounded-full border-[1.5px]',
                        checked
                            ? 'border-plan bg-plan text-primary-foreground'
                            : 'border-[#4a4d58]',
                    )}
                >
                    {checked && <Check className="size-3.5" strokeWidth={3} />}
                </span>
            </button>
            <AnimatePresence initial={false}>
                {checked && children && (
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
                        <div className="border-t border-white/10 px-3.5 py-3.5">
                            {children}
                        </div>
                    </motion.div>
                )}
            </AnimatePresence>
        </div>
    );
}

type Props = {
    data: ComposerData;
    post: Post | null;
    validation: PostValidation | null;
    /** Channels picked on screen. */
    selected: ComposerChannel[];
    mode: WhenMode;
    onMode: (mode: WhenMode) => void;
    value: ScheduleValue;
    onValue: (value: ScheduleValue) => void;
    acting: Acting;
    actionError: string | null;
    limitReached: boolean;
    /** Validation may be older than what is on screen. */
    dirty: boolean;
    disabled: boolean;
    onJump: (issue: PostIssue) => void;
    onRetry: (target: PostTarget) => void;
    onRetryAfterPublish: (target: PostTarget, run: PostAfterPublishRun) => void;
    onUnschedule: () => void;
    workspace: string;
    /** The slot each picked channel would get; asked for while "Next free slot" is chosen. */
    queue: QueuePreviewState;
    repeat: RepeatValue;
    onRepeat: (value: RepeatValue) => void;
    onStopSeries: () => void;
    onApplyToFollowing: () => void;
};

/** Step 3: when it goes out, what still has to be fixed, and how the channels are doing. */
export function WhenStep({
    data,
    post,
    validation,
    selected,
    mode,
    onMode,
    value,
    onValue,
    acting,
    actionError,
    limitReached,
    dirty,
    disabled,
    onJump,
    onRetry,
    onRetryAfterPublish,
    onUnschedule,
    workspace,
    queue,
    repeat,
    onRepeat,
    onStopSeries,
    onApplyToFollowing,
}: Props) {
    const { timezone, posts_per_month: quota } = data;
    const today = todayKey(timezone);
    const busy = acting !== null;
    const scheduledAt =
        post?.status === 'scheduled' && post.scheduled_at
            ? describeWall(wallTime(post.scheduled_at, timezone), today)
            : null;
    const noQuota = limitReached || quota.remaining === 0;
    const count = selected.length;
    const hasStatus =
        post !== null &&
        post.targets.some((target) => target.status !== 'draft');
    // Whether "Add to queue and repeat" can go ahead, and what is in the way when it cannot.
    const queueBlocked =
        post === null || dirty
            ? 'Saving your changes first…'
            : count === 0
              ? 'Pick at least one channel first.'
              : validation?.issues.some((issue) => issue.severity === 'error')
                ? 'Fix what is marked under Check first.'
                : queue.missing.length > 0
                  ? 'Set up queue slots for every channel first.'
                  : noQuota
                    ? 'Your plan has no posts left this month.'
                    : !queue.ready
                      ? 'Looking up the next free slots…'
                      : null;
    const queueReady = queueBlocked === null;

    return (
        <div className="grid gap-5">
            {post && hasStatus && (
                <section aria-label="Channels" className="grid gap-2.5">
                    <TargetList
                        post={post}
                        timezone={timezone}
                        workspace={workspace}
                        busy={busy}
                        onRetry={onRetry}
                        onRetryAfterPublish={onRetryAfterPublish}
                    />
                    {scheduledAt && post.can.unschedule && (
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-2xl border border-white/10 px-3.5 py-3 text-[15px]">
                            <span className="min-w-0 flex-1 basis-44 text-pretty">
                                Scheduled for{' '}
                                <span className="font-mono font-medium">
                                    {scheduledAt}
                                </span>
                                . Pick another time below to move it.
                            </span>
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                data-test="composer-unschedule"
                                disabled={busy}
                                onClick={onUnschedule}
                            >
                                <FileOutput />
                                Move to drafts
                            </Button>
                        </div>
                    )}
                </section>
            )}

            {post?.series && (
                <SeriesPanel
                    post={post}
                    workspace={workspace}
                    timezone={timezone}
                    busy={busy}
                    onStop={onStopSeries}
                    onApply={onApplyToFollowing}
                />
            )}

            <section
                aria-labelledby="composer-check-title"
                className={cn(
                    'grid gap-2.5 transition-opacity',
                    dirty && 'opacity-60',
                )}
            >
                <h3
                    id="composer-check-title"
                    className="font-display text-xl font-extrabold tracking-[-0.02em]"
                >
                    Check
                </h3>
                {validation === null ? (
                    <p className="text-sm text-muted-foreground">
                        Each channel&apos;s rules are checked as soon as there
                        is something to save.
                    </p>
                ) : validation.issues.length === 0 ? (
                    <p
                        data-test="composer-valid"
                        className="flex items-center gap-2 text-[15px] font-medium text-ok"
                    >
                        <CircleCheck className="size-4.5" />
                        {validation.channels.length === 0
                            ? 'Nothing to check yet.'
                            : `Fits ${validation.channels.length === 1 ? 'its channel' : `all ${validation.channels.length} channels`}. Nothing is ever cut to fit.`}
                    </p>
                ) : (
                    <IssueList
                        validation={validation}
                        channels={data.channels}
                        onJump={onJump}
                    />
                )}
            </section>

            {!data.can.publish ? (
                <p
                    data-test="composer-draft-only"
                    className="rounded-2xl border border-white/10 bg-panel-2 px-4 py-3.5 text-[15px] text-pretty"
                >
                    Your role writes drafts. Save it, and an editor or admin
                    will schedule it.
                </p>
            ) : (
                !disabled && (
                    <div
                        role="radiogroup"
                        aria-label="When to publish"
                        className="grid gap-2.5"
                    >
                        <Option
                            icon={CalendarClock}
                            title="Pick a time"
                            description="It goes out on its own at the time you choose."
                            checked={mode === 'at'}
                            disabled={busy}
                            onSelect={() => onMode('at')}
                            test="when-at"
                        >
                            <ScheduleFields
                                value={value}
                                onChange={onValue}
                                timezone={timezone}
                                disabled={busy}
                            />
                            {!post?.series && (
                                <RepeatControl
                                    value={repeat}
                                    onChange={onRepeat}
                                    date={value.date}
                                    time={value.time}
                                    disabled={busy}
                                />
                            )}
                        </Option>
                        <Option
                            icon={ListOrdered}
                            title="Next free slot"
                            description="Each channel takes the next free time of its queue."
                            checked={mode === 'queue'}
                            disabled={busy}
                            onSelect={() => onMode('queue')}
                            test="when-queue"
                        >
                            <div className="grid grid-cols-[minmax(0,1fr)] gap-3.5">
                                <QueuePreviewList
                                    state={queue}
                                    channels={selected}
                                    workspace={workspace}
                                />
                                {!post?.series && (
                                    <QueueRepeat
                                        post={post}
                                        workspace={workspace}
                                        timezone={timezone}
                                        ready={queueReady}
                                        blocked={queueBlocked}
                                        disabled={busy}
                                    />
                                )}
                            </div>
                        </Option>
                        <Option
                            icon={Send}
                            title="Publish now"
                            description={
                                count === 0
                                    ? 'Goes out straight away.'
                                    : `Goes out straight away to ${count === 1 ? selected[0].name : `${count} channels`}.`
                            }
                            checked={mode === 'now'}
                            disabled={busy}
                            onSelect={() => onMode('now')}
                            test="when-now"
                        />
                    </div>
                )
            )}

            {data.can.publish && quota.allowed !== null && (
                <div
                    data-test="composer-quota"
                    className={cn(
                        'grid gap-2 rounded-2xl border px-4 py-3 text-sm',
                        noQuota
                            ? 'border-warn/40 bg-warn/10 text-warn'
                            : 'border-white/10 text-muted-foreground',
                    )}
                >
                    <div className="flex items-center justify-between gap-3">
                        <span className="font-medium">
                            {noQuota
                                ? 'No posts left this month'
                                : 'Posts left this month'}
                        </span>
                        <span className="font-mono">
                            {Math.max(0, quota.remaining ?? 0)} of{' '}
                            {quota.allowed}
                        </span>
                    </div>
                    <span
                        aria-hidden
                        className="h-1.5 overflow-hidden rounded-full bg-white/10"
                    >
                        <span
                            className="block h-full rounded-full"
                            style={{
                                width: `${Math.min(100, (quota.used / Math.max(1, quota.allowed)) * 100)}%`,
                                background: noQuota
                                    ? 'var(--color-warn)'
                                    : 'var(--color-plan)',
                            }}
                        />
                    </span>
                    {noQuota && (
                        <span className="text-pretty">
                            Your plan&apos;s posts for this month are used up,
                            so this cannot be scheduled or published now. It
                            still saves as a draft; each channel counts as one
                            post.{' '}
                            <a
                                href={`${billing(workspace).url}#plans`}
                                data-test="composer-see-plans"
                                className="font-semibold underline underline-offset-4 outline-none hover:no-underline focus-visible:ring-2 focus-visible:ring-foreground"
                            >
                                See plans
                            </a>
                        </span>
                    )}
                </div>
            )}

            {actionError && (
                <p
                    role="alert"
                    data-test="composer-action-error"
                    className="flex items-start gap-2 rounded-2xl border border-bad/40 bg-bad/10 px-4 py-3 text-[15px] font-medium text-pretty text-bad"
                >
                    <CircleAlert className="mt-0.5 size-4.5 shrink-0" />
                    {actionError}
                </p>
            )}
        </div>
    );
}
