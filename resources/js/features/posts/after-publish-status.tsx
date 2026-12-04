import {
    CircleAlert,
    CircleCheck,
    CircleSlash,
    Clock,
    LoaderCircle,
    MessageCircle,
    Repeat2,
    RotateCw,
    Trash2,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { isPlanHold } from '@/features/posts/status';
import { describeWall, todayKey, wallTime } from '@/features/posts/time';
import { cn } from '@/lib/utils';
import { show as billing } from '@/routes/billing';
import type {
    Post,
    PostAfterPublishAction,
    PostAfterPublishRun,
    PostTarget,
} from '@/types';

const actionIcons: Record<PostAfterPublishAction, LucideIcon> = {
    first_comment: MessageCircle,
    repost: Repeat2,
    delete: Trash2,
};

const states: Record<
    PostAfterPublishRun['status'],
    { icon: LucideIcon; className: string; spin?: boolean }
> = {
    done: { icon: CircleCheck, className: 'text-ok' },
    waiting: { icon: Clock, className: 'text-muted-foreground' },
    running: {
        icon: LoaderCircle,
        className: 'text-muted-foreground',
        spin: true,
    },
    failed: { icon: CircleAlert, className: 'text-bad' },
    skipped: { icon: CircleSlash, className: 'text-muted-foreground' },
};

/** How one after-publish action stands, in words. */
export function afterPublishText(
    run: PostAfterPublishRun,
    timezone: string,
): string {
    switch (run.status) {
        case 'done':
            return 'Done';
        case 'running':
            return 'In progress';
        case 'waiting': {
            const when = run.until
                ? `Waiting until ${describeWall(wallTime(run.until, timezone), todayKey(timezone))}`
                : 'Waiting';

            return run.message ? `${when}. ${run.message}` : when;
        }
        case 'failed':
            return `Failed: ${run.message ?? 'It did not go through.'}`;
        case 'skipped':
            return `Skipped: ${run.message ?? 'This channel cannot do it.'}`;
    }
}

/** Every after-publish action of a post, with the channel it belongs to. */
export function afterPublishOf(
    post: Post,
): { target: PostTarget; run: PostAfterPublishRun }[] {
    return post.targets.flatMap((target) =>
        target.after_publish.map((run) => ({ target, run })),
    );
}

/**
 * What happened after one channel was published: the first comment, the
 * repost, the delete later. A failed one says why and can be tried again.
 */
export function AfterPublishList({
    target,
    timezone,
    busy,
    onRetry,
    showChannel = false,
    className,
}: {
    target: PostTarget;
    timezone: string;
    busy: boolean;
    onRetry: (target: PostTarget, run: PostAfterPublishRun) => void;
    /** Name the channel on each line (a list that mixes channels). */
    showChannel?: boolean;
    className?: string;
}) {
    if (target.after_publish.length === 0) {
        return null;
    }

    return (
        <ul
            data-test="after-publish"
            aria-label={`After publishing to ${target.channel.name}`}
            className={cn('grid grid-cols-[minmax(0,1fr)] gap-1.5', className)}
        >
            {target.after_publish.map((run) => {
                const Action = actionIcons[run.action] ?? RotateCw;
                const state = states[run.status];
                const State = state.icon;

                return (
                    <li
                        key={run.id}
                        data-test="after-publish-run"
                        data-action={run.action}
                        data-status={run.status}
                        className={cn(
                            'flex flex-wrap items-center gap-x-2.5 gap-y-1.5 rounded-xl border px-3 py-2 text-[13px]',
                            run.status === 'failed'
                                ? 'border-bad/30 bg-bad/10'
                                : 'border-white/10 bg-white/[0.03]',
                        )}
                    >
                        <Action
                            aria-hidden
                            className="size-3.5 shrink-0 text-muted-foreground"
                        />
                        <span className="font-semibold">
                            {run.label}
                            {showChannel && (
                                <span className="font-normal text-muted-foreground">
                                    {' '}
                                    on {target.channel.name}
                                </span>
                            )}
                        </span>
                        <span
                            className={cn(
                                'flex min-w-0 flex-1 basis-40 items-start gap-1.5 font-medium text-pretty',
                                state.className,
                            )}
                        >
                            <State
                                aria-hidden
                                className={cn(
                                    'mt-0.5 size-3.5 shrink-0',
                                    state.spin && 'motion-safe:animate-spin',
                                )}
                            />
                            <span className="min-w-0 break-words">
                                {afterPublishText(run, timezone)}
                            </span>
                        </span>
                        {run.can.retry && (
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                data-test="after-publish-retry"
                                disabled={busy}
                                onClick={() => onRetry(target, run)}
                            >
                                <RotateCw />
                                Try again
                            </Button>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}

/**
 * The way out of a hold only a plan change ends: a link to the workspace's
 * plans. Renders nothing for any other hold.
 */
export function HoldUpgradeLink({
    target,
    workspace,
}: {
    target: Pick<PostTarget, 'hold'>;
    workspace: string;
}) {
    if (!isPlanHold(target)) {
        return null;
    }

    return (
        <a
            href={`${billing(workspace).url}#plans`}
            data-test="hold-see-plans"
            className="inline-flex h-9 shrink-0 items-center rounded-full border border-warn/40 px-3.5 text-sm font-semibold text-foreground outline-none hover:bg-warn/10 focus-visible:ring-2 focus-visible:ring-foreground"
        >
            See plans
        </a>
    );
}
