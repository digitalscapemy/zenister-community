import { router } from '@inertiajs/react';
import {
    CalendarClock,
    Copy,
    Ellipsis,
    FileOutput,
    Repeat,
    RotateCw,
    Send,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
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
import {
    PostRequestError,
    deletePost,
    duplicatePost,
    publishPostNow,
    reschedulePost,
    retryAfterPublish,
    retryTarget,
    unschedulePost,
} from '@/features/posts/api';
import {
    ScheduleFields,
    scheduleProblem,
    toWall,
} from '@/features/posts/schedule-fields';
import type { ScheduleValue } from '@/features/posts/schedule-fields';
import { excerpt } from '@/features/posts/text';
import { stopSeries } from '@/features/posts/timing-api';
import {
    describeWall,
    isFuture,
    todayKey,
    wallTime,
} from '@/features/posts/time';
import { cn } from '@/lib/utils';
import { edit as editPost } from '@/routes/posts';
import type { Post, PostAfterPublishRun, PostTarget } from '@/types';

/** Menu rows tall enough to tap. */
export const menuItem = 'min-h-10 gap-2.5 rounded-lg px-3 text-[15px]';

/** The sentence to show when an action on a post is refused. */
export function actionError(error: unknown): string {
    if (error instanceof PostRequestError) {
        if (error.code === 'preflight_failed') {
            // The server's sentence names the channel and what is wrong.
            return `${error.body?.message ?? 'This post does not fit all its channels any more.'} Nothing was changed.`;
        }

        if (error.code === 'plan_limit_reached') {
            return 'Your plan has no posts left for that month. The post stays as it is.';
        }

        return error.message;
    }

    return 'Something went wrong. Try again.';
}

type Asking = {
    kind: 'reschedule' | 'publish' | 'delete' | 'stop-repeat';
    post: Post;
};

type Options = {
    workspace: string;
    timezone: string;
    /** A post changed on the server (or `id` was deleted): refresh what shows it. */
    onChange: (post: Post | null, id: string) => void;
};

export type PostActions = {
    /** ID of the post an action is running on. */
    busy: string | null;
    edit: (post: Post) => void;
    duplicate: (post: Post) => void;
    unschedule: (post: Post) => void;
    retry: (post: Post, target: PostTarget) => void;
    /** Try a failed first comment, repost or delete later again. */
    retryAfterPublish: (
        post: Post,
        target: PostTarget,
        run: PostAfterPublishRun,
    ) => void;
    /** Move a scheduled post to another day, keeping its time of day. */
    moveToDay: (post: Post, day: string) => void;
    ask: (kind: Asking['kind'], post: Post) => void;
    /** Render once: the confirm and reschedule dialogs. */
    dialogs: ReactNode;
};

/**
 * Everything that can be done to a post from a list or the calendar, with
 * its toasts and dialogs. Which actions to offer comes from `post.can`.
 */
export function usePostActions({
    workspace,
    timezone,
    onChange,
}: Options): PostActions {
    const [busy, setBusy] = useState<string | null>(null);
    const [asking, setAsking] = useState<Asking | null>(null);

    const run = async (
        post: Post,
        work: () => Promise<{ post: Post } | null>,
        done: string,
    ): Promise<boolean> => {
        setBusy(post.id);

        try {
            const result = await work();

            onChange(result?.post ?? null, post.id);
            toast.success(done);

            return true;
        } catch (error) {
            toast.error(actionError(error));

            // Whatever was refused, show what the post is now.
            if (error instanceof PostRequestError && error.status === 409) {
                onChange(post, post.id);
            }

            return false;
        } finally {
            setBusy(null);
        }
    };

    const actions: Omit<PostActions, 'dialogs'> = {
        busy,
        edit: (post) => router.visit(editPost({ post: post.id }).url),
        duplicate: (post) => {
            setBusy(post.id);

            duplicatePost(workspace, post.id)
                .then(({ post: copy }) => {
                    toast.success('Duplicated as a new draft.');
                    router.visit(editPost({ post: copy.id }).url);
                })
                .catch((error: unknown) => toast.error(actionError(error)))
                .finally(() => setBusy(null));
        },
        unschedule: (post) =>
            void run(
                post,
                () => unschedulePost(workspace, post.id),
                'Moved to drafts.',
            ),
        retry: (post, target) =>
            void run(
                post,
                () => retryTarget(workspace, post.id, target.id),
                `Trying ${target.channel.name} again.`,
            ),
        retryAfterPublish: (post, target, outcome) =>
            void run(
                post,
                () =>
                    retryAfterPublish(
                        workspace,
                        post.id,
                        target.id,
                        outcome.id,
                    ),
                `Trying "${outcome.label.toLowerCase()}" on ${target.channel.name} again.`,
            ),
        moveToDay: (post, day) => {
            if (!post.scheduled_at) {
                return;
            }

            const wall = `${day}T${wallTime(post.scheduled_at, timezone).slice(11)}`;

            if (wall === wallTime(post.scheduled_at, timezone)) {
                return;
            }

            if (!isFuture(wall, timezone)) {
                toast.error('That time has already passed. Pick a later day.');

                return;
            }

            void run(
                post,
                () =>
                    reschedulePost(workspace, post.id, { at: wall, timezone }),
                `Moved to ${describeWall(wall, todayKey(timezone))}.`,
            );
        },
        ask: (kind, post) => setAsking({ kind, post }),
    };

    const close = () => setAsking(null);

    const dialogs = (
        <>
            <Dialog
                open={asking?.kind === 'reschedule'}
                onOpenChange={(open) => !open && close()}
            >
                <DialogContent data-test="reschedule-dialog">
                    {asking?.kind === 'reschedule' && (
                        <RescheduleBody
                            key={asking.post.id}
                            post={asking.post}
                            timezone={timezone}
                            busy={busy !== null}
                            onSubmit={async (wall) => {
                                const moved = await run(
                                    asking.post,
                                    () =>
                                        reschedulePost(
                                            workspace,
                                            asking.post.id,
                                            { at: wall, timezone },
                                        ),
                                    `Moved to ${describeWall(wall, todayKey(timezone))}.`,
                                );

                                if (moved) {
                                    close();
                                }
                            }}
                        />
                    )}
                </DialogContent>
            </Dialog>

            <Dialog
                open={asking?.kind === 'publish'}
                onOpenChange={(open) => !open && close()}
            >
                <DialogContent data-test="publish-dialog">
                    {asking?.kind === 'publish' && (
                        <>
                            <DialogHeader>
                                <DialogTitle>
                                    Publish this post now?
                                </DialogTitle>
                                <DialogDescription>
                                    It goes out straight away to{' '}
                                    {channelCount(asking.post)}. This cannot be
                                    taken back from here.
                                </DialogDescription>
                            </DialogHeader>
                            <Quote post={asking.post} />
                            <DialogFooter>
                                <DialogClose asChild>
                                    <Button type="button" variant="secondary">
                                        Not yet
                                    </Button>
                                </DialogClose>
                                <Button
                                    data-test="publish-confirm"
                                    disabled={busy !== null}
                                    onClick={async () => {
                                        await run(
                                            asking.post,
                                            () =>
                                                publishPostNow(
                                                    workspace,
                                                    asking.post.id,
                                                ),
                                            'Publishing now.',
                                        );
                                        close();
                                    }}
                                >
                                    <Send />
                                    Publish now
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>

            <Dialog
                open={asking?.kind === 'delete'}
                onOpenChange={(open) => !open && close()}
            >
                <DialogContent data-test="delete-dialog">
                    {asking?.kind === 'delete' && (
                        <>
                            <DialogHeader>
                                <DialogTitle>Delete this post?</DialogTitle>
                                <DialogDescription>
                                    {asking.post.status === 'draft'
                                        ? 'The draft is removed for everyone in the workspace.'
                                        : 'It is removed from Plan and nothing more goes out. Anything already published stays on the platform.'}{' '}
                                    This cannot be undone.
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
                                    data-test="delete-confirm"
                                    disabled={busy !== null}
                                    onClick={async () => {
                                        await run(
                                            asking.post,
                                            async () => {
                                                await deletePost(
                                                    workspace,
                                                    asking.post.id,
                                                );

                                                return null;
                                            },
                                            'Post deleted.',
                                        );
                                        close();
                                    }}
                                >
                                    <Trash2 />
                                    Delete
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>

            <Dialog
                open={asking?.kind === 'stop-repeat'}
                onOpenChange={(open) => !open && close()}
            >
                <DialogContent data-test="stop-repeat-dialog">
                    {asking?.kind === 'stop-repeat' && asking.post.series && (
                        <>
                            <DialogHeader>
                                <DialogTitle>Stop repeating?</DialogTitle>
                                <DialogDescription>
                                    This post repeats:{' '}
                                    <strong className="text-foreground">
                                        {asking.post.series.summary}
                                    </strong>
                                    . Stopping deletes its upcoming posts that
                                    have not gone out yet, the ones you edited
                                    included. What is already published stays.
                                    This cannot be undone.
                                </DialogDescription>
                            </DialogHeader>
                            <Quote post={asking.post} />
                            <DialogFooter>
                                <DialogClose asChild>
                                    <Button type="button" variant="secondary">
                                        Keep repeating
                                    </Button>
                                </DialogClose>
                                <Button
                                    variant="destructive"
                                    data-test="stop-repeat-confirm"
                                    disabled={busy !== null}
                                    onClick={async () => {
                                        const { post } = asking;
                                        const upcoming =
                                            post.status === 'draft' ||
                                            post.status === 'scheduled';

                                        await run(
                                            post,
                                            async () => {
                                                const { series } =
                                                    await stopSeries(
                                                        workspace,
                                                        post.series?.id ?? '',
                                                    );

                                                // An upcoming post goes with the series; one that went out only loses the mark.
                                                return upcoming
                                                    ? null
                                                    : {
                                                          post: {
                                                              ...post,
                                                              series: post.series
                                                                  ? {
                                                                        ...post.series,
                                                                        ...series,
                                                                    }
                                                                  : null,
                                                          },
                                                      };
                                            },
                                            'Stopped repeating. Upcoming posts were removed.',
                                        );
                                        close();
                                    }}
                                >
                                    <Repeat />
                                    Stop repeating
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );

    return { ...actions, dialogs };
}

function channelCount(post: Post): string {
    const count = post.targets.filter(
        (target) => target.status === 'draft' || target.status === 'scheduled',
    ).length;

    return count === 1 ? '1 channel' : `${count} channels`;
}

function Quote({ post }: { post: Post }) {
    return (
        <p className="line-clamp-3 rounded-2xl border border-white/10 bg-panel-2 px-4 py-3 text-[15px] text-pretty">
            {excerpt(post.text, 220) || (
                <span className="text-muted-foreground">No text</span>
            )}
        </p>
    );
}

function RescheduleBody({
    post,
    timezone,
    busy,
    onSubmit,
}: {
    post: Post;
    timezone: string;
    busy: boolean;
    onSubmit: (wall: string) => void;
}) {
    const [value, setValue] = useState<ScheduleValue>(() => {
        const wall = post.scheduled_at
            ? wallTime(post.scheduled_at, timezone)
            : '';

        return { date: wall.slice(0, 10), time: wall.slice(11) };
    });
    const wall = toWall(value);
    const problem = scheduleProblem(value, timezone);

    return (
        <form
            className="grid gap-5"
            onSubmit={(event) => {
                event.preventDefault();

                if (wall && !problem) {
                    onSubmit(wall);
                }
            }}
        >
            <DialogHeader>
                <DialogTitle>Move to another time</DialogTitle>
                <DialogDescription>
                    Every channel of this post that is still scheduled moves
                    with it.
                </DialogDescription>
            </DialogHeader>
            <ScheduleFields
                value={value}
                onChange={setValue}
                timezone={timezone}
            />
            <DialogFooter>
                <DialogClose asChild>
                    <Button type="button" variant="secondary">
                        Cancel
                    </Button>
                </DialogClose>
                <Button
                    type="submit"
                    data-test="reschedule-confirm"
                    disabled={busy || problem !== null}
                >
                    <CalendarClock />
                    Move post
                </Button>
            </DialogFooter>
        </form>
    );
}

/** The "more" menu of a post. Only what `post.can` allows is listed. */
export function PostMenu({
    post,
    actions,
    className,
}: {
    post: Post;
    actions: PostActions;
    className?: string;
}) {
    const { can } = post;

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button
                    type="button"
                    data-test="post-menu"
                    aria-label="Post actions"
                    disabled={actions.busy === post.id}
                    className={cn(
                        'grid size-10 shrink-0 place-items-center rounded-full border border-white/10 bg-panel-2 text-foreground transition-colors outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-foreground disabled:opacity-50',
                        className,
                    )}
                >
                    <Ellipsis className="size-4.5" />
                </button>
            </DropdownMenuTrigger>
            {/* Edit/Open is not here: every row that shows this menu has its own Edit button. */}
            <DropdownMenuContent align="end" className="min-w-52">
                {can.reschedule && (
                    <DropdownMenuItem
                        className={menuItem}
                        onSelect={() => actions.ask('reschedule', post)}
                    >
                        <CalendarClock />
                        Move to another time
                    </DropdownMenuItem>
                )}
                {can.publish_now && (
                    <DropdownMenuItem
                        className={menuItem}
                        onSelect={() => actions.ask('publish', post)}
                    >
                        <Send />
                        Publish now
                    </DropdownMenuItem>
                )}
                {can.retry &&
                    post.targets
                        .filter((target) => target.can.retry)
                        .map((target) => (
                            <DropdownMenuItem
                                className={menuItem}
                                key={target.id}
                                onSelect={() => actions.retry(post, target)}
                            >
                                <RotateCw />
                                Retry {target.channel.name}
                            </DropdownMenuItem>
                        ))}
                {can.unschedule && (
                    <DropdownMenuItem
                        className={menuItem}
                        onSelect={() => actions.unschedule(post)}
                    >
                        <FileOutput />
                        Move to drafts
                    </DropdownMenuItem>
                )}
                {can.duplicate && (
                    <DropdownMenuItem
                        className={menuItem}
                        onSelect={() => actions.duplicate(post)}
                    >
                        <Copy />
                        Duplicate
                    </DropdownMenuItem>
                )}
                {post.series?.can.stop && (
                    <DropdownMenuItem
                        className={menuItem}
                        data-test="post-stop-repeat"
                        onSelect={() => actions.ask('stop-repeat', post)}
                    >
                        <Repeat />
                        Stop repeating
                    </DropdownMenuItem>
                )}
                {can.delete && (
                    <>
                        {(can.reschedule ||
                            can.publish_now ||
                            can.retry ||
                            can.unschedule ||
                            can.duplicate ||
                            post.series?.can.stop) && <DropdownMenuSeparator />}
                        <DropdownMenuItem
                            className={menuItem}
                            variant="destructive"
                            onSelect={() => actions.ask('delete', post)}
                        >
                            <Trash2 />
                            Delete
                        </DropdownMenuItem>
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
