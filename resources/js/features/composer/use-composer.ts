import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import {
    draftFromPost,
    emptyDraft,
    isBlank,
    toInput,
} from '@/features/composer/draft';
import type { Draft } from '@/features/composer/draft';
import {
    PostRequestError,
    createPost,
    deletePost,
    duplicatePost,
    errorMessage,
    getComposerData,
    getPost,
    isAbort,
    publishPostNow,
    reschedulePost,
    retryAfterPublish,
    retryTarget,
    schedulePost,
    unschedulePost,
    updatePost,
} from '@/features/posts/api';
import { describeWall, todayKey, wallTime } from '@/features/posts/time';
import {
    queuePost,
    repeatPost,
    stopSeries,
    updateSeries,
} from '@/features/posts/timing-api';
import { plan } from '@/routes';
import { edit as editPost } from '@/routes/posts';
import type { ComposerData, Post, PostValidation, RepeatInput } from '@/types';

export type SaveState =
    /** Nothing to save. */
    | { kind: 'idle' }
    | { kind: 'saving' }
    | { kind: 'saved'; at: number }
    /** The connection or the server failed; it is tried again. */
    | { kind: 'error'; message: string }
    /** The server refuses these changes until they are fixed (a scheduled post that no longer fits). */
    | { kind: 'refused'; message: string }
    /** Saved somewhere else since it was opened. */
    | { kind: 'stale' };

export type Acting =
    | 'schedule'
    | 'publish'
    | 'unschedule'
    | 'duplicate'
    | 'delete'
    | 'retry'
    | 'save'
    | null;

type Options = {
    workspace: string;
    /** The post being edited; `null` for a new one. */
    postId: string | null;
    timezone: string;
    /** A channel to start a new post with. */
    channel: string | null;
};

type Session = {
    draft: Draft;
    post: Post | null;
    /** JSON of the last input the server accepted. */
    saved: string;
    /** JSON the server refused: not sent again until it changes. */
    refused: string | null;
    running: Promise<boolean> | null;
    stale: boolean;
    dirty: boolean;
    /** Leaving on purpose: the unsaved-changes guard stands down. */
    leaving: boolean;
    retry: number | null;
};

const json = (draft: Draft) => JSON.stringify(toInput(draft));

/**
 * The composer's state: the draft on screen, the post on the server, and
 * the autosave between them. Saves run one at a time; each carries the
 * revision the last one returned.
 */
export function useComposer({ workspace, postId, timezone, channel }: Options) {
    const [data, setData] = useState<ComposerData | null>(null);
    const [loadError, setLoadError] = useState<{
        message: string;
        missing: boolean;
    } | null>(null);
    const [attempt, setAttempt] = useState(0);
    const [draft, setDraft] = useState<Draft>(emptyDraft);
    const [post, setPost] = useState<Post | null>(null);
    const [validation, setValidation] = useState<PostValidation | null>(null);
    const [savedJson, setSavedJson] = useState(() => json(emptyDraft));
    const [save, setSave] = useState<SaveState>({ kind: 'idle' });
    const [acting, setActing] = useState<Acting>(null);
    const [actionError, setActionError] = useState<string | null>(null);
    const [limitReached, setLimitReached] = useState(false);

    const session = useRef<Session>({
        draft: emptyDraft,
        post: null,
        saved: json(emptyDraft),
        refused: null,
        running: null,
        stale: false,
        dirty: false,
        leaving: false,
        retry: null,
    });

    const ready = data !== null && loadError === null;
    const readOnly = post !== null && !post.can.update;
    const currentJson = json(draft);
    const dirty =
        ready &&
        !readOnly &&
        currentJson !== savedJson &&
        (post !== null || !isBlank(draft));

    useEffect(() => {
        session.current.draft = draft;
        session.current.dirty = dirty;
    }, [draft, dirty]);

    /** Take the server's word for what the post is now. */
    const adopt = useCallback(
        (next: Post, checked?: PostValidation, resetDraft = false) => {
            const state = session.current;

            state.post = next;
            setPost(next);

            if (checked) {
                setValidation(checked);
            }

            if (resetDraft) {
                const fresh = draftFromPost(next);

                state.draft = fresh;
                state.saved = json(fresh);
                state.refused = null;
                state.stale = false;
                setDraft(fresh);
                setSavedJson(state.saved);
                setSave({ kind: 'idle' });
            }
        },
        [],
    );

    // Open: what the composer offers, and the post when there is one.
    useEffect(() => {
        if (!workspace) {
            return;
        }

        const controller = new AbortController();

        Promise.all([
            getComposerData(workspace, controller.signal),
            postId ? getPost(workspace, postId, controller.signal) : null,
        ])
            .then(([composer, saved]) => {
                setLoadError(null);
                setData(composer);

                if (saved) {
                    adopt(saved.post, saved.validation, true);

                    return;
                }

                const picked = composer.channels.find(
                    (item) => item.id === channel && item.can_publish,
                );

                if (picked) {
                    setDraft({
                        ...emptyDraft,
                        targets: [
                            {
                                channel_id: picked.id,
                                text: null,
                                media: null,
                                options: {},
                                post_type: null,
                                scheduled_at: null,
                            },
                        ],
                    });
                }
            })
            .catch((error: unknown) => {
                if (!isAbort(error)) {
                    setLoadError({
                        message: errorMessage(error),
                        missing:
                            error instanceof PostRequestError &&
                            error.status === 404,
                    });
                }
            });

        return () => controller.abort();
    }, [workspace, postId, channel, adopt, attempt]);

    const flushRef = useRef<() => Promise<boolean>>(async () => false);

    /**
     * Send what is on screen, unless it is already saved. Resolves true
     * when the server has everything.
     */
    const flush = useCallback(async (): Promise<boolean> => {
        const state = session.current;

        if (state.running) {
            await state.running;
        }

        const input = toInput(state.draft);
        const body = JSON.stringify(input);

        if (body === state.saved) {
            return true;
        }

        if (state.stale || body === state.refused) {
            return false;
        }

        if (state.post === null && isBlank(state.draft)) {
            return true;
        }

        if (state.retry !== null) {
            window.clearTimeout(state.retry);
            state.retry = null;
        }

        setSave({ kind: 'saving' });

        state.running = (async () => {
            try {
                const current = state.post;
                const result = current
                    ? await updatePost(workspace, current.id, {
                          ...input,
                          timezone,
                          revision: current.revision,
                      })
                    : await createPost(workspace, { ...input, timezone });

                state.post = result.post;
                state.saved = body;
                state.refused = null;
                state.dirty = JSON.stringify(toInput(state.draft)) !== body;
                setPost(result.post);
                setValidation(result.validation);
                setSavedJson(body);
                setSave({ kind: 'saved', at: Date.now() });

                if (!current) {
                    // The draft now has an address of its own.
                    router.replace({
                        url: editPost({
                            post: result.post.id,
                        }).url,
                        preserveState: true,
                        preserveScroll: true,
                    });
                }

                return true;
            } catch (error) {
                if (error instanceof PostRequestError) {
                    if (error.code === 'stale_revision') {
                        state.stale = true;
                        setSave({ kind: 'stale' });

                        return false;
                    }

                    if (
                        error.status >= 400 &&
                        error.status < 500 &&
                        error.status !== 419 &&
                        error.status !== 429
                    ) {
                        state.refused = body;

                        if (error.body?.validation) {
                            setValidation(error.body.validation);
                        }

                        setSave({
                            kind: 'refused',
                            message:
                                error.code === 'preflight_failed'
                                    ? 'Not saved: this post is scheduled, so it has to keep fitting its channels. Fix the issues, or move it to drafts first.'
                                    : `Not saved: ${error.message}`,
                        });

                        return false;
                    }
                }

                setSave({ kind: 'error', message: errorMessage(error) });

                // Keep trying while the page is open.
                state.retry = window.setTimeout(() => {
                    state.retry = null;
                    void flushRef.current();
                }, 6000);

                return false;
            } finally {
                state.running = null;
            }
        })();

        const saved = await state.running;

        // Typed on while it was saving: send the rest.
        if (saved && JSON.stringify(toInput(state.draft)) !== state.saved) {
            return flushRef.current();
        }

        return saved;
    }, [workspace, timezone]);

    useEffect(() => {
        flushRef.current = flush;
    }, [flush]);

    // Autosave: a little after the typing stops.
    useEffect(() => {
        if (!dirty) {
            return;
        }

        const timer = window.setTimeout(() => void flush(), 1200);

        return () => window.clearTimeout(timer);
    }, [dirty, currentJson, flush]);

    // Leaving with unsaved changes asks first.
    useEffect(() => {
        const state = session.current;

        const beforeUnload = (event: BeforeUnloadEvent) => {
            if (state.dirty && !state.leaving) {
                event.preventDefault();
            }
        };

        window.addEventListener('beforeunload', beforeUnload);

        const off = router.on('before', (event) => {
            if (
                state.dirty &&
                !state.leaving &&
                !window.confirm(
                    'Your latest changes are not saved yet. Leave anyway?',
                )
            ) {
                event.preventDefault();
            }
        });

        return () => {
            window.removeEventListener('beforeunload', beforeUnload);
            off();

            if (state.retry !== null) {
                window.clearTimeout(state.retry);
            }
        };
    }, []);

    const leave = useCallback(
        (query?: Record<string, string>) => {
            session.current.leaving = true;
            router.visit(plan({ query }).url);
        },
        [workspace],
    );

    /** Back to Plan, saving first. Unsaved changes that cannot be saved are asked about. */
    const close = async () => {
        const saved = await flush();

        if (
            !saved &&
            session.current.dirty &&
            !window.confirm(
                'Your latest changes could not be saved. Leave without them?',
            )
        ) {
            return;
        }

        leave();
    };

    const fail = (error: unknown) => {
        if (error instanceof PostRequestError) {
            if (error.code === 'preflight_failed' && error.body?.validation) {
                setValidation(error.body.validation);
                setActionError(
                    'This post does not fit every channel yet. Fix the issues listed below, then try again.',
                );

                return;
            }

            if (error.code === 'plan_limit_reached') {
                setLimitReached(true);
                setActionError(null);

                return;
            }
        }

        setActionError(errorMessage(error));
    };

    /** Save, then run something on the saved post. */
    const withPost = async (
        kind: Exclude<Acting, null>,
        work: (saved: Post) => Promise<void>,
    ) => {
        setActing(kind);
        setActionError(null);

        try {
            const saved = await flush();
            const current = session.current.post;

            if (!saved) {
                if (session.current.refused !== null || session.current.stale) {
                    setActionError(
                        'Your changes are not saved yet. Sort that out first (see the note at the top).',
                    );
                }

                return;
            }

            if (!current) {
                setActionError(
                    'Write something first: there is nothing to save yet.',
                );

                return;
            }

            await work(current);
        } catch (error) {
            fail(error);
        } finally {
            setActing(null);
        }
    };

    const refresh = async (id: string) => {
        const fresh = await getPost(workspace, id);

        adopt(fresh.post, fresh.validation, !session.current.dirty);
    };

    const actions = {
        saveDraft: () =>
            withPost('save', async () => {
                toast.success('Draft saved.');
            }),
        /**
         * Schedule the draft channels, or move the scheduled ones, to a wall
         * time. With `repeat`, the post also becomes the first of a series.
         */
        schedule: (wall: string, repeat: RepeatInput | null = null) =>
            withPost('schedule', async (current) => {
                const input = { at: wall, timezone };

                if (repeat) {
                    const { series } = await repeatPost(workspace, current.id, {
                        ...input,
                        repeat,
                    });

                    toast.success(`Scheduled. ${series.summary}.`);
                    leave();

                    return;
                }

                await (current.can.schedule
                    ? schedulePost(workspace, current.id, input)
                    : reschedulePost(workspace, current.id, input));

                toast.success(
                    `Scheduled for ${describeWall(wall, todayKey(timezone))}.`,
                );
                leave();
            }),
        /** "Add to queue": each channel takes its next free slot. */
        queue: () =>
            withPost('schedule', async (current) => {
                const { post: queued } = await queuePost(workspace, current.id);

                toast.success(
                    queued.scheduled_at
                        ? `Added to the queue. First out ${describeWall(
                              wallTime(queued.scheduled_at, timezone),
                              todayKey(timezone),
                          )}.`
                        : 'Added to the queue.',
                );
                leave();
            }),
        /** Stop the repeating post this one belongs to: its upcoming posts are removed. */
        stopSeries: () =>
            withPost('delete', async (current) => {
                if (!current.series) {
                    return;
                }

                await stopSeries(workspace, current.series.id);
                toast.success(
                    'Stopped repeating. Upcoming posts were removed.',
                );
                leave();
            }),
        /** Make this post's content the content of every upcoming post of its series. */
        applyToFollowing: () =>
            withPost('save', async (current) => {
                if (!current.series) {
                    return;
                }

                await updateSeries(workspace, current.series.id, {
                    from_post_id: current.id,
                });
                await refresh(current.id);
                toast.success('Upcoming posts now use this content.');
            }),
        publishNow: () =>
            withPost('publish', async (current) => {
                await publishPostNow(workspace, current.id);
                toast.success('Publishing now.');
                leave();
            }),
        unschedule: () =>
            withPost('unschedule', async (current) => {
                const result = await unschedulePost(workspace, current.id);

                adopt(result.post);
                await refresh(current.id);
                toast.success('Moved to drafts.');
            }),
        retry: (targetId: string) =>
            withPost('retry', async (current) => {
                const result = await retryTarget(
                    workspace,
                    current.id,
                    targetId,
                );

                adopt(result.post);
                await refresh(current.id);
                toast.success('Trying again.');
            }),
        /** Try a failed first comment, repost or delete later of one channel again. */
        retryAfterPublish: (targetId: string, runId: string) =>
            withPost('retry', async (current) => {
                const result = await retryAfterPublish(
                    workspace,
                    current.id,
                    targetId,
                    runId,
                );

                adopt(result.post);
                await refresh(current.id);
                toast.success('Trying again.');
            }),
        duplicate: () =>
            withPost('duplicate', async (current) => {
                const { post: copy } = await duplicatePost(
                    workspace,
                    current.id,
                );

                session.current.leaving = true;
                toast.success('Duplicated as a new draft.');
                router.visit(
                    editPost({ post: copy.id }).url,
                );
            }),
        /** Delete the post (no save first: it is going away). */
        remove: async () => {
            const current = session.current.post;

            if (!current) {
                leave();

                return;
            }

            setActing('delete');
            setActionError(null);

            try {
                if (session.current.running) {
                    await session.current.running;
                }

                await deletePost(workspace, current.id);
                toast.success('Post deleted.');
                leave();
            } catch (error) {
                fail(error);
            } finally {
                setActing(null);
            }
        },
        /** After "changed somewhere else": show the server's version. */
        reload: async () => {
            const current = session.current.post;

            if (!current) {
                return;
            }

            try {
                const fresh = await getPost(workspace, current.id);

                adopt(fresh.post, fresh.validation, true);
            } catch (error) {
                setActionError(errorMessage(error));
            }
        },
    };

    return {
        data,
        loadError,
        retryLoad: () => {
            setLoadError(null);
            setAttempt((value) => value + 1);
        },
        ready,
        readOnly,
        draft,
        setDraft,
        post,
        validation,
        dirty,
        save,
        acting,
        actionError,
        clearActionError: () => setActionError(null),
        limitReached,
        close,
        ...actions,
    };
}

export type Composer = ReturnType<typeof useComposer>;
