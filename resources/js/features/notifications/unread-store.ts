import { useSyncExternalStore } from 'react';

/**
 * The number on the bell of the navigation rail.
 *
 * Every page gets it from the server (`notificationsUnread`, a shared
 * Inertia prop), so it is right after each navigation. In between, the
 * panel knows better: it has just read the list, or marked something read.
 * It hands that count to this store together with the prop it replaces;
 * as soon as the server sends a different number, the server wins again.
 */
type Live = { count: number; replaces: number };

let live: Live | null = null;
const listeners = new Set<() => void>();

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

/** Called by the panel with the unread count it just got, and the prop that count is newer than. */
export function setLiveNotificationsUnread(
    count: number,
    replaces: number,
): void {
    if (live?.count === count && live.replaces === replaces) {
        return;
    }

    live = { count, replaces };
    listeners.forEach((listener) => listener());
}

/** The count to show: the panel's while the server's has not moved on, else the server's. */
export function useNotificationsUnread(
    fromServer: number | null | undefined,
): number {
    const current = useSyncExternalStore(
        subscribe,
        () => live,
        () => null,
    );
    const server = fromServer ?? 0;

    return current !== null && current.replaces === server
        ? current.count
        : server;
}
