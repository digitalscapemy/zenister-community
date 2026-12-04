import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    Check,
    ChevronLeft,
    CircleAlert,
    CircleCheck,
    CloudOff,
    Copy,
    Ellipsis,
    Eye,
    FileOutput,
    PencilLine,
    RefreshCw,
    Repeat,
    Save,
    Send,
    Trash2,
    TriangleAlert,
} from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useRef, useState } from 'react';
import type { CSSProperties, ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import { ChannelsStep } from '@/features/composer/channels-step';
import { ContentStep } from '@/features/composer/content-step';
import { isBlank, placeOf } from '@/features/composer/draft';
import { Preview } from '@/features/composer/preview';
import { useQueuePreview } from '@/features/composer/queue-preview';
import {
    repeatOff,
    repeatProblem,
    toRepeatInput,
} from '@/features/composer/repeat-control';
import type { RepeatValue } from '@/features/composer/repeat-control';
import { useComposer } from '@/features/composer/use-composer';
import type { SaveState } from '@/features/composer/use-composer';
import { TargetList, WhenStep } from '@/features/composer/when-step';
import type { WhenMode } from '@/features/composer/when-step';
import { menuItem } from '@/features/posts/post-actions';
import { PostStatusChip } from '@/features/posts/post-bits';
import { scheduleProblem, toWall } from '@/features/posts/schedule-fields';
import type { ScheduleValue } from '@/features/posts/schedule-fields';
import {
    addDays,
    describeWall,
    isFuture,
    timeOf,
    todayKey,
    wallTime,
} from '@/features/posts/time';
import { ease, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { plan } from '@/routes';
import type { PostIssue } from '@/types';

type Props = {
    /** The post being edited; `null` for a new one. */
    postId: string | null;
    /** The workspace's IANA timezone. */
    timezone: string;
    prefill: { date: string | null; channel: string | null };
};

const STEPS = [
    { name: 'Content', lead: 'What do you want to', accent: 'share?' },
    { name: 'Channels', lead: 'Where should it', accent: 'go?' },
    { name: 'When', lead: 'When should it', accent: 'go out?' },
] as const;

/** The time a new post starts with: the day it was started from, else tomorrow morning. */
function firstSchedule(date: string | null, timezone: string): ScheduleValue {
    const today = todayKey(timezone);

    if (date !== null && date >= today) {
        if (isFuture(`${date}T09:00`, timezone)) {
            return { date, time: '09:00' };
        }

        // Later today: the start of the next hour.
        const next = wallTime(new Date(Date.now() + 60 * 60 * 1000), timezone);

        return { date: next.slice(0, 10), time: `${next.slice(11, 13)}:00` };
    }

    return { date: addDays(today, 1), time: '09:00' };
}

function SaveBadge({
    save,
    dirty,
    readOnly,
    timezone,
}: {
    save: SaveState;
    dirty: boolean;
    readOnly: boolean;
    timezone: string;
}) {
    let content: ReactNode = null;
    let tone = 'text-muted-foreground';

    if (readOnly) {
        content = (
            <>
                <Eye className="size-4" />
                Read only
            </>
        );
    } else if (save.kind === 'saving') {
        content = (
            <>
                <Spinner className="size-4" />
                Saving…
            </>
        );
    } else if (save.kind === 'stale') {
        tone = 'text-warn';
        content = (
            <>
                <TriangleAlert className="size-4" />
                Changed elsewhere
            </>
        );
    } else if (save.kind === 'refused') {
        tone = 'text-bad';
        content = (
            <>
                <CircleAlert className="size-4" />
                Not saved
            </>
        );
    } else if (save.kind === 'error') {
        tone = 'text-bad';
        content = (
            <>
                <CloudOff className="size-4" />
                Not saved, retrying
            </>
        );
    } else if (dirty) {
        content = (
            <>
                <PencilLine className="size-4" />
                Unsaved changes
            </>
        );
    } else if (save.kind === 'saved') {
        tone = 'text-ok';
        content = (
            <>
                <CircleCheck className="size-4" />
                Saved {timeOf(new Date(save.at), timezone)}
            </>
        );
    }

    return (
        <span
            role="status"
            aria-live="polite"
            data-test="save-status"
            data-state={
                readOnly
                    ? 'readonly'
                    : dirty && save.kind === 'saved'
                      ? 'dirty'
                      : save.kind
            }
            className={cn(
                'flex min-h-6 items-center gap-1.5 text-sm font-medium whitespace-nowrap',
                tone,
            )}
        >
            {content}
        </span>
    );
}

export default function Composer({ postId, timezone, prefill }: Props) {
    const { currentTeam } = usePage().props;
    const workspace = currentTeam?.slug ?? '';
    const composer = useComposer({
        workspace,
        postId,
        timezone,
        channel: prefill.channel,
    });
    const { data, draft, post, validation, dirty, save, acting, readOnly } =
        composer;

    const [step, setStep] = useState(0);
    const [direction, setDirection] = useState(1);
    const [pane, setPane] = useState<'write' | 'preview'>('write');
    const [previewChannel, setPreviewChannel] = useState<string | null>(null);
    const [mode, setMode] = useState<WhenMode>('at');
    const [fallback] = useState(() => firstSchedule(prefill.date, timezone));
    const [chosen, setChosen] = useState<ScheduleValue | null>(null);
    const [focus, setFocus] = useState<{ id: string; tick: number } | null>(
        null,
    );
    const [confirming, setConfirming] = useState<
        'publish' | 'delete' | 'stop-repeat' | null
    >(null);
    const [repeat, setRepeat] = useState<RepeatValue>(repeatOff);
    const queue = useQueuePreview(
        workspace,
        draft.targets.map((target) => target.channel_id),
        mode === 'queue' && step === 2,
    );

    const scheduledWall =
        post?.status === 'scheduled' && post.scheduled_at
            ? wallTime(post.scheduled_at, timezone)
            : null;
    const value: ScheduleValue =
        chosen ??
        (scheduledWall
            ? {
                  date: scheduledWall.slice(0, 10),
                  time: scheduledWall.slice(11),
              }
            : fallback);
    const wall = toWall(value);

    const go = (next: number) => {
        setDirection(next > step ? 1 : -1);
        setStep(next);
    };

    // "Show me": go to the step, then put the focus on the field.
    useEffect(() => {
        if (!focus) {
            return;
        }

        const timer = window.setTimeout(() => {
            const element = document.getElementById(focus.id);

            element?.scrollIntoView({ block: 'center', behavior: 'smooth' });
            element?.focus({ preventScroll: true });
        }, 320);

        return () => window.clearTimeout(timer);
    }, [focus]);

    const jump = (issue: PostIssue) => {
        const place = placeOf(issue, draft);

        setPane('write');
        go(place.step);
        setFocus({ id: place.id, tick: Date.now() });
    };

    // Ctrl+S saves now; the browser's own "save page" stays out of the way.
    const saveRef = useRef(composer.saveDraft);

    useEffect(() => {
        saveRef.current = composer.saveDraft;
    });

    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            if (
                (event.ctrlKey || event.metaKey) &&
                event.key.toLowerCase() === 's'
            ) {
                event.preventDefault();
                void saveRef.current();
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, []);

    const title = postId === null && post === null ? 'New post' : 'Edit post';
    const planUrl = plan().url;

    if (composer.loadError) {
        return (
            <Shell>
                <Head title={title} />
                <div className="m-auto grid max-w-md justify-items-start gap-4 rounded-[22px] border border-white/10 bg-panel/85 p-7 backdrop-blur-xl">
                    <h1 className="font-display text-3xl leading-none font-extrabold tracking-[-0.03em]">
                        {composer.loadError.missing
                            ? 'This post is gone'
                            : 'The composer did not open'}
                    </h1>
                    <p
                        role="alert"
                        className="text-[15px] text-pretty text-muted-foreground"
                    >
                        {composer.loadError.missing
                            ? 'It may have been deleted. Your other posts are on Plan.'
                            : composer.loadError.message}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        {!composer.loadError.missing && (
                            <Button onClick={composer.retryLoad}>
                                <RefreshCw />
                                Try again
                            </Button>
                        )}
                        <Button asChild variant="secondary">
                            <Link href={planUrl}>Back to Plan</Link>
                        </Button>
                    </div>
                </div>
            </Shell>
        );
    }

    if (!data || (postId !== null && post === null)) {
        return (
            <Shell>
                <Head title={title} />
                <div className="m-auto grid justify-items-center gap-3 text-muted-foreground">
                    <Spinner className="size-7" />
                    <span>Opening the composer</span>
                </div>
            </Shell>
        );
    }

    const selected = data.channels.filter((channel) =>
        draft.targets.some((target) => target.channel_id === channel.id),
    );
    const errors = (validation?.issues ?? []).filter(
        (issue) => issue.severity === 'error',
    );
    const busy = acting !== null;
    const canPublish = data.can.publish && !readOnly;
    const noQuota =
        composer.limitReached || data.posts_per_month.remaining === 0;
    const today = todayKey(timezone);
    const moving = post !== null && !post.can.schedule && post.can.reschedule;
    const repeating = mode === 'at' && !post?.series ? repeat : repeatOff;
    const unchanged =
        moving &&
        mode === 'at' &&
        wall === scheduledWall &&
        repeating.frequency === 'off';
    const withoutSlots = selected.filter((channel) =>
        queue.missing.includes(channel.id),
    );

    /** Why the main button cannot be used yet, in words. */
    const blocker = !canPublish
        ? null
        : isBlank(draft) && post === null
          ? 'Write something first.'
          : draft.targets.length === 0
            ? 'Pick at least one channel.'
            : noQuota
              ? 'No posts left this month on your plan.'
              : errors.length > 0 && !dirty
                ? `Fix ${errors.length === 1 ? 'the issue' : `${errors.length} issues`} first.`
                : mode === 'at'
                  ? (scheduleProblem(value, timezone) ??
                    repeatProblem(repeating, value.date))
                  : mode === 'queue'
                    ? withoutSlots.length > 0
                        ? `Set up queue slots for ${withoutSlots.map((channel) => channel.name).join(', ')} first.`
                        : queue.error
                          ? 'The queue could not be read. Try again in a moment.'
                          : !queue.ready
                            ? 'Looking up the next free slots.'
                            : null
                    : null;

    const primary = (() => {
        if (readOnly) {
            return null;
        }

        if (step < 2) {
            return (
                <Button
                    type="button"
                    data-test="composer-next"
                    onClick={() => go(step + 1)}
                >
                    Next: {STEPS[step + 1].name}
                    <ArrowRight />
                </Button>
            );
        }

        if (!canPublish) {
            return (
                <Button
                    type="button"
                    data-test="composer-save-primary"
                    disabled={busy}
                    onClick={() => void composer.saveDraft()}
                >
                    <Save />
                    Save draft
                </Button>
            );
        }

        if (unchanged && !dirty) {
            return (
                <Button
                    type="button"
                    data-test="composer-done"
                    disabled={busy}
                    onClick={() => void composer.close()}
                >
                    <Check />
                    Done
                </Button>
            );
        }

        if (mode === 'now') {
            return (
                <Button
                    type="button"
                    data-test="composer-publish"
                    disabled={busy || blocker !== null}
                    onClick={() => setConfirming('publish')}
                >
                    <Send />
                    Publish now
                </Button>
            );
        }

        if (mode === 'queue') {
            return (
                <Button
                    type="button"
                    data-test="composer-queue"
                    disabled={busy || blocker !== null}
                    onClick={() => void composer.queue()}
                >
                    {acting === 'schedule' && <Spinner />}
                    Add to queue
                </Button>
            );
        }

        return (
            <Button
                type="button"
                data-test="composer-schedule"
                disabled={busy || blocker !== null || wall === null}
                onClick={() =>
                    wall &&
                    void composer.schedule(wall, toRepeatInput(repeating))
                }
            >
                {acting === 'schedule' && <Spinner />}
                {repeating.frequency !== 'off'
                    ? 'Schedule and repeat'
                    : moving
                      ? 'Move post'
                      : 'Schedule'}
            </Button>
        );
    })();

    return (
        <Shell>
            <Head title={title} />

            <header className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 pt-3.5 sm:px-5">
                <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    data-test="composer-close"
                    onClick={() => void composer.close()}
                >
                    <ChevronLeft />
                    Plan
                </Button>
                <h1 className="font-display text-xl font-extrabold tracking-[-0.02em]">
                    {title}
                </h1>
                {post && post.status !== 'draft' && (
                    <PostStatusChip post={post} size="sm" />
                )}
                <SaveBadge
                    save={save}
                    dirty={dirty}
                    readOnly={readOnly}
                    timezone={timezone}
                />

                <div className="ml-auto flex items-center gap-2">
                    <div
                        role="group"
                        aria-label="Show"
                        className="inline-flex rounded-full bg-panel-2 p-1 lg:hidden"
                    >
                        {(['write', 'preview'] as const).map((name) => (
                            <button
                                key={name}
                                type="button"
                                aria-pressed={pane === name}
                                data-test={`pane-${name}`}
                                onClick={() => setPane(name)}
                                className={cn(
                                    'relative h-9 rounded-full px-3.5 text-sm font-semibold capitalize outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                    pane === name
                                        ? 'text-foreground'
                                        : 'text-muted-foreground',
                                )}
                            >
                                {pane === name && (
                                    <motion.span
                                        layoutId="composer-pane"
                                        transition={spring}
                                        className="absolute inset-0 rounded-full bg-[#33363f]"
                                    />
                                )}
                                <span className="relative">{name}</span>
                            </button>
                        ))}
                    </div>

                    {post && (post.can.duplicate || post.can.delete) && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <button
                                    type="button"
                                    data-test="composer-menu"
                                    aria-label="More actions"
                                    disabled={busy}
                                    className="grid size-10 place-items-center rounded-full border border-white/10 bg-panel-2 outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-foreground disabled:opacity-50"
                                >
                                    <Ellipsis className="size-4.5" />
                                </button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align="end"
                                className="min-w-52"
                            >
                                {post.can.duplicate && (
                                    <DropdownMenuItem
                                        className={menuItem}
                                        onSelect={() =>
                                            void composer.duplicate()
                                        }
                                    >
                                        <Copy />
                                        Duplicate
                                    </DropdownMenuItem>
                                )}
                                {post.can.unschedule && (
                                    <DropdownMenuItem
                                        className={menuItem}
                                        onSelect={() =>
                                            void composer.unschedule()
                                        }
                                    >
                                        <FileOutput />
                                        Move to drafts
                                    </DropdownMenuItem>
                                )}
                                {post.can.delete && (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem
                                            className={menuItem}
                                            variant="destructive"
                                            onSelect={() =>
                                                setConfirming('delete')
                                            }
                                        >
                                            <Trash2 />
                                            Delete
                                        </DropdownMenuItem>
                                    </>
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                </div>
            </header>

            <AnimatePresence initial={false}>
                {save.kind === 'stale' && (
                    <Notice key="stale" tone="warn" test="composer-stale">
                        <span className="min-w-0 flex-1 basis-56 text-pretty">
                            This post was changed somewhere else since you
                            opened it, so your latest edits were not saved.
                            Reload to continue from the saved version.
                        </span>
                        <Button
                            size="sm"
                            variant="secondary"
                            data-test="composer-reload"
                            onClick={() => void composer.reload()}
                        >
                            <RefreshCw />
                            Reload post
                        </Button>
                    </Notice>
                )}
                {(save.kind === 'refused' || save.kind === 'error') && (
                    <Notice key="unsaved" tone="bad" test="composer-unsaved">
                        <span className="min-w-0 flex-1 basis-56 text-pretty">
                            {save.kind === 'error'
                                ? `${save.message} Your text stays here and is sent again in a moment.`
                                : save.message}
                        </span>
                    </Notice>
                )}
                {readOnly && post && (
                    <Notice
                        key="readonly"
                        tone="plain"
                        test="composer-readonly"
                    >
                        <span className="min-w-0 flex-1 basis-56 text-pretty">
                            {post.status === 'publishing'
                                ? 'This post is going out right now, so it cannot be changed.'
                                : post.status === 'published' ||
                                    post.status === 'partial'
                                  ? 'This post has gone out, so it can no longer be changed.'
                                  : 'Your role can look at this post but not change it.'}
                        </span>
                        {post.can.duplicate && (
                            <Button
                                size="sm"
                                variant="secondary"
                                disabled={busy}
                                onClick={() => void composer.duplicate()}
                            >
                                <Copy />
                                Duplicate as new
                            </Button>
                        )}
                    </Notice>
                )}
            </AnimatePresence>

            <div className="grid min-h-0 flex-1 gap-4 p-4 sm:px-5 lg:grid-cols-[minmax(0,1fr)_minmax(360px,440px)]">
                <section
                    aria-label="Preview"
                    className={cn(
                        'min-h-0 min-w-0 [scrollbar-width:thin] [scrollbar-color:#3a3d47_transparent] flex-col items-center overflow-y-auto py-2 lg:flex',
                        pane === 'preview' ? 'flex' : 'hidden',
                    )}
                >
                    <div className="my-auto w-full">
                        <Preview
                            draft={draft}
                            selected={selected}
                            validation={validation}
                            active={previewChannel}
                            onActive={setPreviewChannel}
                        />
                    </div>
                </section>

                <aside
                    aria-label="Post"
                    className={cn(
                        'min-h-0 min-w-0 flex-col rounded-[22px] border border-white/10 bg-panel/85 backdrop-blur-xl lg:flex',
                        pane === 'write' ? 'flex' : 'hidden',
                    )}
                >
                    <div className="flex items-center gap-2 px-5 pt-5">
                        <div
                            role="tablist"
                            aria-label="Steps"
                            className="flex items-center gap-1.5"
                        >
                            {STEPS.map((item, index) => (
                                <button
                                    key={item.name}
                                    type="button"
                                    role="tab"
                                    aria-selected={step === index}
                                    aria-label={`Step ${index + 1}: ${item.name}`}
                                    data-test={`composer-step-${index}`}
                                    onClick={() => go(index)}
                                    className="grid h-10 place-items-center rounded-full px-1 outline-none focus-visible:ring-2 focus-visible:ring-foreground"
                                >
                                    <motion.span
                                        layout
                                        transition={spring}
                                        className={cn(
                                            'block h-1.5 rounded-full',
                                            step === index
                                                ? 'w-6 bg-plan'
                                                : 'w-1.5 bg-[#3a3d47]',
                                        )}
                                    />
                                </button>
                            ))}
                        </div>
                        <span className="text-[13px] text-muted-foreground">
                            {step + 1} of 3: {STEPS[step].name}
                        </span>
                    </div>

                    <div className="min-h-0 flex-1 [scrollbar-width:thin] [scrollbar-color:#3a3d47_transparent] overflow-x-clip overflow-y-auto px-5 pt-2 pb-4">
                        <AnimatePresence
                            mode="wait"
                            initial={false}
                            custom={direction}
                        >
                            <motion.div
                                key={step}
                                role="tabpanel"
                                custom={direction}
                                initial="enter"
                                animate="center"
                                exit="leave"
                                variants={{
                                    enter: (way: number) => ({
                                        opacity: 0,
                                        x: way * 28,
                                    }),
                                    center: {
                                        opacity: 1,
                                        x: 0,
                                        transition: ease,
                                    },
                                    leave: (way: number) => ({
                                        opacity: 0,
                                        x: way * -28,
                                        transition: { duration: 0.12 },
                                    }),
                                }}
                                className="grid gap-5"
                            >
                                <h2 className="font-display text-[34px] leading-none font-extrabold tracking-[-0.035em] text-balance">
                                    {STEPS[step].lead}{' '}
                                    <span className="text-plan">
                                        {STEPS[step].accent}
                                    </span>
                                </h2>

                                {step === 0 && (
                                    <ContentStep
                                        draft={draft}
                                        onChange={composer.setDraft}
                                        selected={selected}
                                        validation={validation}
                                        maxParts={data.max_thread_parts}
                                        disabled={readOnly}
                                    />
                                )}
                                {step === 1 && (
                                    <ChannelsStep
                                        workspace={workspace}
                                        channels={data.channels}
                                        draft={draft}
                                        onChange={composer.setDraft}
                                        post={post}
                                        validation={validation}
                                        disabled={readOnly}
                                        canAfterPublish={data.can.publish}
                                    />
                                )}
                                {step === 2 &&
                                    (readOnly && post ? (
                                        <TargetList
                                            post={post}
                                            timezone={timezone}
                                            workspace={workspace}
                                            busy={busy}
                                            onRetry={(target) =>
                                                void composer.retry(target.id)
                                            }
                                            onRetryAfterPublish={(
                                                target,
                                                run,
                                            ) =>
                                                void composer.retryAfterPublish(
                                                    target.id,
                                                    run.id,
                                                )
                                            }
                                        />
                                    ) : (
                                        <WhenStep
                                            data={data}
                                            post={post}
                                            validation={validation}
                                            selected={selected}
                                            mode={mode}
                                            onMode={setMode}
                                            value={value}
                                            onValue={setChosen}
                                            acting={acting}
                                            actionError={composer.actionError}
                                            limitReached={composer.limitReached}
                                            dirty={dirty}
                                            disabled={readOnly}
                                            onJump={jump}
                                            onRetry={(target) =>
                                                void composer.retry(target.id)
                                            }
                                            onRetryAfterPublish={(
                                                target,
                                                run,
                                            ) =>
                                                void composer.retryAfterPublish(
                                                    target.id,
                                                    run.id,
                                                )
                                            }
                                            onUnschedule={() =>
                                                void composer.unschedule()
                                            }
                                            workspace={workspace}
                                            queue={queue}
                                            repeat={repeat}
                                            onRepeat={setRepeat}
                                            onStopSeries={() =>
                                                setConfirming('stop-repeat')
                                            }
                                            onApplyToFollowing={() =>
                                                void composer.applyToFollowing()
                                            }
                                        />
                                    ))}
                            </motion.div>
                        </AnimatePresence>
                    </div>

                    <footer className="grid gap-2.5 border-t border-white/10 px-5 pt-3.5 pb-4">
                        {step < 2 && composer.actionError && (
                            <p
                                role="alert"
                                className="text-sm font-medium text-bad"
                            >
                                {composer.actionError}
                            </p>
                        )}
                        {!readOnly &&
                            validation &&
                            draft.targets.length > 0 && (
                                <button
                                    type="button"
                                    data-test="composer-summary"
                                    onClick={() => go(2)}
                                    className={cn(
                                        'flex items-center gap-2 justify-self-start rounded-full text-left text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                        errors.length > 0
                                            ? 'text-bad'
                                            : 'text-ok',
                                    )}
                                >
                                    {errors.length > 0 ? (
                                        <CircleAlert className="size-4 shrink-0" />
                                    ) : (
                                        <CircleCheck className="size-4 shrink-0" />
                                    )}
                                    {errors.length > 0
                                        ? `${errors.length} ${errors.length === 1 ? 'issue' : 'issues'} to fix before it can go out`
                                        : `Ready for ${selected.length === 1 ? selected[0].name : `${selected.length} channels`}`}
                                </button>
                            )}
                        {step === 2 &&
                            blocker &&
                            !readOnly &&
                            !(unchanged && !dirty) && (
                                <p
                                    data-test="composer-blocker"
                                    className="text-sm text-muted-foreground"
                                >
                                    {blocker}
                                </p>
                            )}
                        <div className="flex items-center gap-2">
                            {step > 0 && (
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="ghost"
                                    aria-label="Back"
                                    data-test="composer-back"
                                    onClick={() => go(step - 1)}
                                >
                                    <ChevronLeft />
                                </Button>
                            )}
                            {!readOnly && (canPublish || step < 2) && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    data-test="composer-save"
                                    disabled={busy}
                                    onClick={() => void composer.saveDraft()}
                                    className="text-muted-foreground hover:text-foreground"
                                >
                                    Save draft
                                </Button>
                            )}
                            <span className="ml-auto">{primary}</span>
                            {readOnly && step < 2 && (
                                <Button
                                    type="button"
                                    onClick={() => go(step + 1)}
                                >
                                    Next: {STEPS[step + 1].name}
                                    <ArrowRight />
                                </Button>
                            )}
                            {readOnly && step === 2 && (
                                <Button
                                    type="button"
                                    onClick={() => void composer.close()}
                                >
                                    Back to Plan
                                </Button>
                            )}
                        </div>
                    </footer>
                </aside>
            </div>

            <Dialog
                open={confirming === 'publish'}
                onOpenChange={(open) => !open && setConfirming(null)}
            >
                <DialogContent data-test="composer-publish-dialog">
                    <DialogHeader>
                        <DialogTitle>Publish this post now?</DialogTitle>
                        <DialogDescription>
                            It goes out straight away to{' '}
                            {selected.length === 1
                                ? selected[0].name
                                : `${selected.length} channels`}
                            . This cannot be taken back from here.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Not yet
                            </Button>
                        </DialogClose>
                        <Button
                            data-test="composer-publish-confirm"
                            disabled={busy}
                            onClick={() => {
                                setConfirming(null);
                                void composer.publishNow();
                            }}
                        >
                            <Send />
                            Publish now
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={confirming === 'delete'}
                onOpenChange={(open) => !open && setConfirming(null)}
            >
                <DialogContent data-test="composer-delete-dialog">
                    <DialogHeader>
                        <DialogTitle>Delete this post?</DialogTitle>
                        <DialogDescription>
                            {post?.status === 'draft'
                                ? 'The draft is removed for everyone in the workspace.'
                                : 'It is removed from Plan and nothing more goes out. Anything already published stays on the platform.'}{' '}
                            This cannot be undone.
                            {scheduledWall &&
                                ` It was scheduled for ${describeWall(scheduledWall, today)}.`}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Keep post
                            </Button>
                        </DialogClose>
                        <Button
                            variant="destructive"
                            data-test="composer-delete-confirm"
                            disabled={busy}
                            onClick={() => {
                                setConfirming(null);
                                void composer.remove();
                            }}
                        >
                            <Trash2 />
                            Delete
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={confirming === 'stop-repeat'}
                onOpenChange={(open) => !open && setConfirming(null)}
            >
                <DialogContent data-test="composer-stop-repeat-dialog">
                    <DialogHeader>
                        <DialogTitle>Stop repeating?</DialogTitle>
                        <DialogDescription>
                            {post?.series?.summary}. Stopping deletes its
                            upcoming posts that have not gone out yet
                            {post?.status === 'draft' ||
                            post?.status === 'scheduled'
                                ? ', this one included'
                                : ''}
                            . What is already published stays. This cannot be
                            undone.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Keep repeating
                            </Button>
                        </DialogClose>
                        <Button
                            variant="destructive"
                            data-test="composer-stop-repeat-confirm"
                            disabled={busy}
                            onClick={() => {
                                setConfirming(null);
                                void composer.stopSeries();
                            }}
                        >
                            <Repeat />
                            Stop repeating
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Shell>
    );
}

/** The full-screen frame: opens with a small scale and fade. */
function Shell({ children }: { children: ReactNode }) {
    return (
        <motion.div
            initial={{ opacity: 0, scale: 0.98 }}
            animate={{ opacity: 1, scale: 1 }}
            transition={ease}
            style={{ '--c': 'var(--color-plan)' } as CSSProperties}
            data-test="composer"
            className="flex h-full flex-col"
        >
            {children}
        </motion.div>
    );
}

function Notice({
    tone,
    test,
    children,
}: {
    tone: 'warn' | 'bad' | 'plain';
    test: string;
    children: ReactNode;
}) {
    return (
        <motion.div
            role={tone === 'plain' ? 'status' : 'alert'}
            data-test={test}
            initial={{ opacity: 0, y: -8 }}
            animate={{ opacity: 1, y: 0, transition: ease }}
            exit={{ opacity: 0, transition: { duration: 0.1 } }}
            className={cn(
                'mx-4 mt-3 flex flex-wrap items-center gap-3 rounded-[18px] border px-4 py-3 text-[15px] font-medium sm:mx-5',
                tone === 'warn' && 'border-warn/40 bg-warn/10 text-warn',
                tone === 'bad' && 'border-bad/40 bg-bad/10 text-bad',
                tone === 'plain' &&
                    'border-white/10 bg-panel/85 text-foreground',
            )}
        >
            {children}
        </motion.div>
    );
}
