import SavedReplyController from '@/actions/App/Http/Controllers/Inbox/SavedReplyController';
import ThreadController from '@/actions/App/Http/Controllers/Inbox/ThreadController';
import ThreadMessageController from '@/actions/App/Http/Controllers/Inbox/ThreadMessageController';
import { request } from '@/features/posts/api';
import type {
    BulkAction,
    BulkResponse,
    InboxMessage,
    InboxThreadDetail,
    MessageAction,
    SavedReply,
    ThreadFilters,
    ThreadListResponse,
    ThreadResponse,
    ThreadStatus,
} from './types';

/** The thread list, one page. `before` is the `next` of the page before. */
export function listThreads(
    workspace: string,
    filters: ThreadFilters,
    before: string | null,
    signal?: AbortSignal,
): Promise<ThreadListResponse> {
    const query: Record<string, string> = { status: filters.status };

    if (filters.kind !== 'all') {
        query.kind = filters.kind;
    }

    if (filters.channel) {
        query.channel = filters.channel;
    }

    if (filters.assignee !== 'anyone') {
        query.assignee = filters.assignee;
    }

    if (filters.unread) {
        query.unread = '1';
    }

    if (filters.q.trim() !== '') {
        query.q = filters.q.trim();
    }

    if (before) {
        query.before = before;
    }

    return request(
        ThreadController.index({ query }),
        undefined,
        signal,
    );
}

export function getThread(
    workspace: string,
    thread: string,
    signal?: AbortSignal,
): Promise<ThreadResponse> {
    return request(
        ThreadController.show({ thread }),
        undefined,
        signal,
    );
}

export function updateThread(
    workspace: string,
    thread: string,
    changes: {
        status?: ThreadStatus;
        assignee_id?: number | null;
        /** A time to come back at, or null to come back now. */
        snoozed_until?: string | null;
    },
): Promise<{ thread: InboxThreadDetail }> {
    return request(
        ThreadController.update({ thread }),
        changes,
    );
}

/** Answers with the workspace's unread count after reading. */
export function markRead(
    workspace: string,
    thread: string,
): Promise<{ ok: boolean; unread: number }> {
    return request(ThreadController.read({ thread }));
}

/** One action on many conversations. */
export function bulkUpdate(
    workspace: string,
    body: {
        ids: string[];
        action: BulkAction;
        assignee_id?: number | null;
        snoozed_until?: string | null;
    },
): Promise<BulkResponse> {
    return request(ThreadController.bulk(), body);
}

/** Ask every channel again now. Answers with how many pulls were queued. */
export function refreshInbox(workspace: string): Promise<{ queued: number }> {
    return request(ThreadController.sync());
}

export function sendReply(
    workspace: string,
    thread: string,
    body: { text: string; mark_done?: boolean; saved_reply_id?: string | null },
): Promise<{ message: InboxMessage; thread: InboxThreadDetail }> {
    return request(
        ThreadMessageController.reply({ thread }),
        body,
    );
}

export function addNote(
    workspace: string,
    thread: string,
    text: string,
): Promise<{ message: InboxMessage }> {
    return request(
        ThreadMessageController.note({ thread }),
        { text },
    );
}

export function retryReply(
    workspace: string,
    thread: string,
    message: string,
): Promise<{ message: InboxMessage }> {
    return request(
        ThreadMessageController.retry({
            thread,
            message,
        }),
    );
}

export function actOnMessage(
    workspace: string,
    thread: string,
    message: string,
    action: MessageAction,
): Promise<{ message: InboxMessage }> {
    return request(
        ThreadMessageController.act({
            thread,
            message,
        }),
        { action },
    );
}

export async function listSavedReplies(
    workspace: string,
    signal?: AbortSignal,
): Promise<SavedReply[]> {
    const response = await request<{ data: SavedReply[] }>(
        SavedReplyController.index(),
        undefined,
        signal,
    );

    return response.data;
}

export async function saveSavedReply(
    workspace: string,
    reply: { id?: string; title: string; body: string },
): Promise<SavedReply> {
    const response = await request<{ data: SavedReply }>(
        reply.id
            ? SavedReplyController.update({
                  reply: reply.id,
              })
            : SavedReplyController.store(),
        { title: reply.title, body: reply.body },
    );

    return response.data;
}

export function deleteSavedReply(
    workspace: string,
    reply: string,
): Promise<unknown> {
    return request(
        SavedReplyController.destroy({ reply }),
    );
}
