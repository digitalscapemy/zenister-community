import { useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { errorMessage, isAbort } from '@/features/posts/api';
import {
    actOnMessage,
    addNote,
    bulkUpdate,
    getThread,
    listThreads,
    markRead,
    refreshInbox,
    retryReply,
    sendReply,
    updateThread,
} from './api';
import type {
    BulkAction,
    InboxMessage,
    InboxThread,
    InboxThreadDetail,
    MessageAction,
    ThreadFilters,
    ThreadListResponse,
    ThreadPlace,
    ThreadStatus,
} from './types';
import { setLiveInboxUnread } from './unread-store';

/** New items are looked for this often while the tab is visible. */
const POLL_MS = 20_000;

export const DEFAULT_FILTERS: ThreadFilters = {
    status: 'open',
    kind: 'all',
    channel: null,
    assignee: 'anyone',
    unread: false,
    q: '',
};

/** Which of the three lists a conversation is in right now. */
export function placeOf(thread: InboxThread): ThreadPlace {
    if (thread.status === 'done') {
        return 'done';
    }

    return thread.snoozed_until !== null &&
        Date.parse(thread.snoozed_until) > Date.now()
        ? 'snoozed'
        : 'open';
}

/** What a change to a conversation may hold. */
export type ThreadChanges = {
    status?: ThreadStatus;
    assignee_id?: number | null;
    /** A time to come back at, or null to come back now. */
    snoozed_until?: string | null;
};

type ListState = {
    /** The filters these threads answer. */
    key: string;
    threads: InboxThread[] | null;
    next: string | null;
    counts: ThreadListResponse['counts'] | null;
    checkedAt: string | null;
    error: string | null;
    loadingMore: boolean;
};

type Conversation = {
    id: string;
    thread: InboxThreadDetail | null;
    messages: InboxMessage[];
    participantThreads: number;
    error: string | null;
};

const emptyList: ListState = {
    key: '',
    threads: null,
    next: null,
    counts: null,
    checkedAt: null,
    error: null,
    loadingMore: false,
};

/**
 * Everything the Inbox screen knows: the filtered thread list, the open
 * conversation, what is ticked for a bulk action, and what can be done to
 * them. List and conversation are read again every 20 seconds, so a new
 * comment or a teammate's reply shows up without a reload, and the unread
 * count goes to the navigation rail each time.
 */
export function useInbox(workspace: string, initialThread: string | null) {
    const [filters, setFilters] = useState<ThreadFilters>(DEFAULT_FILTERS);
    const [query, setQuery] = useState(DEFAULT_FILTERS);
    const [list, setList] = useState<ListState>(emptyList);
    const [selected, setSelected] = useState<string | null>(initialThread);
    const [conversation, setConversation] = useState<Conversation | null>(null);
    const [refreshing, setRefreshing] = useState(false);
    /** The conversations ticked for a bulk action. */
    const [picked, setPicked] = useState<string[]>([]);
    const [bulkBusy, setBulkBusy] = useState(false);

    const queryRef = useRef(query);
    const selectedRef = useRef(selected);
    const key = JSON.stringify(query);

    // What an answer is checked against when it comes back: the filters and the conversation of now.
    useEffect(() => {
        queryRef.current = query;
        selectedRef.current = selected;
    }, [query, selected]);

    // Typing in the search box does not ask the server on every key.
    useEffect(() => {
        const timer = window.setTimeout(() => setQuery(filters), 250);

        return () => window.clearTimeout(timer);
    }, [filters]);

    /** Read the first page. `quiet` keeps what is on screen until the answer is in. */
    const loadList = useCallback(
        async (quiet: boolean, signal?: AbortSignal) => {
            const asked = queryRef.current;

            try {
                const page = await listThreads(workspace, asked, null, signal);

                if (asked !== queryRef.current) {
                    return;
                }

                // The navigation rail shows the same number.
                setLiveInboxUnread({ workspace, count: page.counts.unread });

                setList((current) => {
                    // Keep the older pages the person already loaded.
                    const fresh = new Set(page.data.map((thread) => thread.id));
                    const oldest = page.data.at(-1)?.last_message_at;
                    const kept =
                        quiet &&
                        current.key === JSON.stringify(asked) &&
                        current.threads &&
                        oldest
                            ? current.threads.filter(
                                  (thread) =>
                                      !fresh.has(thread.id) &&
                                      thread.last_message_at <= oldest,
                              )
                            : [];

                    return {
                        key: JSON.stringify(asked),
                        threads: [...page.data, ...kept],
                        next: kept.length > 0 ? current.next : page.next,
                        counts: page.counts,
                        checkedAt: page.checked_at,
                        error: null,
                        loadingMore: false,
                    };
                });
            } catch (error) {
                if (isAbort(error) || asked !== queryRef.current) {
                    return;
                }

                // A failed background refresh leaves the list as it is.
                if (!quiet) {
                    setList({
                        ...emptyList,
                        key: JSON.stringify(asked),
                        error: errorMessage(error),
                    });
                }
            }
        },
        [workspace],
    );

    const loadConversation = useCallback(
        async (id: string, quiet: boolean, signal?: AbortSignal) => {
            try {
                const data = await getThread(workspace, id, signal);

                if (selectedRef.current !== id) {
                    return;
                }

                setConversation({
                    id,
                    thread: data.thread,
                    messages: data.messages,
                    participantThreads: data.participant_threads,
                    error: null,
                });
            } catch (error) {
                if (isAbort(error) || selectedRef.current !== id || quiet) {
                    return;
                }

                setConversation({
                    id,
                    thread: null,
                    messages: [],
                    participantThreads: 0,
                    error: errorMessage(error),
                });
            }
        },
        [workspace],
    );

    useEffect(() => {
        const controller = new AbortController();

        // Another list: what was ticked belongs to the one before.
        setPicked([]);
        void loadList(false, controller.signal);

        return () => controller.abort();
    }, [query, loadList]);

    // Leaving the Inbox: the rail goes back to the number the server sends.
    useEffect(() => () => setLiveInboxUnread(null), []);

    useEffect(() => {
        if (selected === null) {
            return;
        }

        const controller = new AbortController();

        void loadConversation(selected, false, controller.signal).then(() => {
            // Opening a conversation reads it.
            setList((current) => ({
                ...current,
                threads:
                    current.threads?.map((thread) =>
                        thread.id === selected && thread.unread
                            ? {
                                  ...thread,
                                  unread: false,
                                  unread_count: 0,
                                  back_from_snooze: false,
                              }
                            : thread,
                    ) ?? null,
            }));
        });
        void markRead(workspace, selected)
            .then((result) =>
                setLiveInboxUnread({ workspace, count: result.unread }),
            )
            .catch(() => undefined);

        return () => controller.abort();
    }, [selected, workspace, loadConversation]);

    useEffect(() => {
        const timer = window.setInterval(() => {
            if (document.visibilityState !== 'visible') {
                return;
            }

            void loadList(true);

            if (selectedRef.current) {
                void loadConversation(selectedRef.current, true);
            }
        }, POLL_MS);

        return () => window.clearInterval(timer);
    }, [loadList, loadConversation]);

    const loadMore = useCallback(async () => {
        const asked = queryRef.current;
        const before = list.next;

        if (!before || list.loadingMore) {
            return;
        }

        setList((current) => ({ ...current, loadingMore: true }));

        try {
            const page = await listThreads(workspace, asked, before);

            if (asked !== queryRef.current) {
                return;
            }

            setList((current) => {
                const seen = new Set(
                    (current.threads ?? []).map((thread) => thread.id),
                );

                return {
                    ...current,
                    threads: [
                        ...(current.threads ?? []),
                        ...page.data.filter((thread) => !seen.has(thread.id)),
                    ],
                    next: page.next,
                    loadingMore: false,
                };
            });
        } catch (error) {
            setList((current) => ({ ...current, loadingMore: false }));
            toast.error(errorMessage(error));
        }
    }, [workspace, list.next, list.loadingMore]);

    /** Put a changed thread into the list (or take it out when it left the filter). */
    const mergeThread = useCallback((thread: InboxThreadDetail) => {
        setConversation((current) =>
            current?.id === thread.id ? { ...current, thread } : current,
        );
        setList((current) => ({
            ...current,
            threads:
                current.threads
                    ?.map((row) =>
                        row.id === thread.id ? { ...row, ...thread } : row,
                    )
                    .filter(
                        (row) =>
                            row.id !== thread.id ||
                            placeOf(row) === queryRef.current.status,
                    ) ?? null,
        }));
    }, []);

    const putMessage = useCallback(
        (threadId: string, message: InboxMessage) => {
            setConversation((current) => {
                if (current?.id !== threadId) {
                    return current;
                }

                const known = current.messages.some(
                    (entry) => entry.id === message.id,
                );

                return {
                    ...current,
                    messages: known
                        ? current.messages.map((entry) =>
                              entry.id === message.id ? message : entry,
                          )
                        : [...current.messages, message],
                };
            });
        },
        [],
    );

    const reply = useCallback(
        async (
            threadId: string,
            text: string,
            options: { markDone?: boolean; savedReplyId?: string | null } = {},
        ): Promise<boolean> => {
            try {
                const result = await sendReply(workspace, threadId, {
                    text,
                    mark_done: options.markDone ?? false,
                    saved_reply_id: options.savedReplyId ?? null,
                });

                putMessage(threadId, result.message);
                mergeThread(result.thread);
                void loadList(true);

                return true;
            } catch (error) {
                toast.error(errorMessage(error));

                return false;
            }
        },
        [workspace, putMessage, mergeThread, loadList],
    );

    const note = useCallback(
        async (threadId: string, text: string): Promise<boolean> => {
            try {
                const result = await addNote(workspace, threadId, text);

                putMessage(threadId, result.message);

                return true;
            } catch (error) {
                toast.error(errorMessage(error));

                return false;
            }
        },
        [workspace, putMessage],
    );

    const retry = useCallback(
        async (threadId: string, messageId: string) => {
            try {
                const result = await retryReply(workspace, threadId, messageId);

                putMessage(threadId, result.message);
            } catch (error) {
                toast.error(errorMessage(error));
            }
        },
        [workspace, putMessage],
    );

    const act = useCallback(
        async (threadId: string, messageId: string, action: MessageAction) => {
            try {
                const result = await actOnMessage(
                    workspace,
                    threadId,
                    messageId,
                    action,
                );

                putMessage(threadId, result.message);

                if (result.message.action_error) {
                    toast.error(result.message.action_error);
                }
            } catch (error) {
                toast.error(errorMessage(error));
            }
        },
        [workspace, putMessage],
    );

    const update = useCallback(
        async (threadId: string, changes: ThreadChanges): Promise<boolean> => {
            try {
                const result = await updateThread(workspace, threadId, changes);

                mergeThread(result.thread);
                void loadList(true);

                return true;
            } catch (error) {
                toast.error(errorMessage(error));

                return false;
            }
        },
        [workspace, mergeThread, loadList],
    );

    const togglePicked = useCallback((id: string) => {
        setPicked((current) =>
            current.includes(id)
                ? current.filter((entry) => entry !== id)
                : [...current, id],
        );
    }, []);

    /** One action on every ticked conversation. */
    const bulk = useCallback(
        async (
            action: BulkAction,
            options: {
                assignee_id?: number | null;
                snoozed_until?: string | null;
            } = {},
        ): Promise<boolean> => {
            if (picked.length === 0) {
                return false;
            }

            setBulkBusy(true);

            try {
                const result = await bulkUpdate(workspace, {
                    ids: picked,
                    action,
                    ...options,
                });
                const changed = new Map(
                    result.data.map((thread) => [thread.id, thread]),
                );
                const refused = Object.values(result.failed);

                setLiveInboxUnread({ workspace, count: result.counts.unread });
                setList((current) => ({
                    ...current,
                    counts: result.counts,
                    threads:
                        current.threads
                            ?.map((row) => changed.get(row.id) ?? row)
                            .filter(
                                (row) =>
                                    !changed.has(row.id) ||
                                    placeOf(row) === queryRef.current.status,
                            ) ?? null,
                }));
                setPicked([]);

                if (refused.length > 0) {
                    toast.error(
                        refused.length === 1
                            ? refused[0]
                            : `${refused.length} conversations were left as they are. ${refused[0]}`,
                    );
                } else {
                    toast.success(
                        `${changed.size} conversation${changed.size === 1 ? '' : 's'} updated.`,
                    );
                }

                // The open conversation may be one of them.
                if (selectedRef.current && changed.has(selectedRef.current)) {
                    void loadConversation(selectedRef.current, true);
                }

                void loadList(true);

                return true;
            } catch (error) {
                toast.error(errorMessage(error));

                return false;
            } finally {
                setBulkBusy(false);
            }
        },
        [workspace, picked, loadList, loadConversation],
    );

    const refresh = useCallback(async () => {
        setRefreshing(true);

        try {
            const result = await refreshInbox(workspace);

            toast.success(
                result.queued > 0
                    ? 'Checking your channels for new messages.'
                    : 'Nothing to check: no channel has an inbox yet.',
            );

            // The pulls run in the background: look again shortly.
            window.setTimeout(() => void loadList(true), 4000);
        } catch (error) {
            toast.error(errorMessage(error));
        } finally {
            setRefreshing(false);
        }
    }, [workspace, loadList]);

    return {
        filters,
        setFilters,
        // Until the answer for the current filters is in, the list is loading.
        list: list.key === key ? list : emptyList,
        loadMore,
        retryList: () => loadList(false),
        selected,
        select: setSelected,
        // Null while the conversation that was just opened is still loading.
        conversation:
            selected !== null && conversation?.id === selected
                ? conversation
                : null,
        reply,
        note,
        retry,
        act,
        update,
        refresh,
        refreshing,
        picked,
        setPicked,
        togglePicked,
        bulk,
        bulkBusy,
    };
}

export type Inbox = ReturnType<typeof useInbox>;
