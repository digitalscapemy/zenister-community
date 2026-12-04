import { useSyncExternalStore } from 'react';

/**
 * The number on the Inbox item of the navigation rail.
 *
 * Every page gets it from the server (`inboxUnread`, a shared Inertia
 * prop), so it is right after each navigation. While the Inbox screen is
 * open it reads the list every 20 seconds anyway, and hands the count it
 * got to this store, which the rail prefers over the prop. Leaving the
 * Inbox clears the store, and the prop of the next page takes over.
 */
type Live = { workspace: string; count: number };

let live: Live | null = null;
const listeners = new Set<() => void>();

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

/** Called by the Inbox screen with the unread count it just read; `null` when it closes. */
export function setLiveInboxUnread(next: Live | null): void {
    if (live?.workspace === next?.workspace && live?.count === next?.count) {
        return;
    }

    live = next;
    listeners.forEach((listener) => listener());
}

/**
 * The count to show for a workspace: the live one when the Inbox screen is
 * feeding it, else what the server sent. `null` = no badge at all (the plan
 * has no inbox, or the role cannot see it).
 */
export function useInboxUnread(
    workspace: string | undefined,
    fromServer: number | null | undefined,
): number | null {
    const current = useSyncExternalStore(
        subscribe,
        () => live,
        () => null,
    );

    if (fromServer === null || fromServer === undefined || !workspace) {
        return null;
    }

    return current?.workspace === workspace ? current.count : fromServer;
}
