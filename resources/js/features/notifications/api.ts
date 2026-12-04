import NotificationController from '@/actions/App/Http/Controllers/Notifications/NotificationController';
import { request } from '@/features/posts/api';
import type { NotificationPage } from './types';

/** One page of the signed-in person's notifications, newest first. `cursor` is the `next` of the page before. */
export function listNotifications(
    cursor: string | null,
    signal?: AbortSignal,
): Promise<NotificationPage> {
    return request(
        NotificationController.index({
            query: cursor ? { cursor } : {},
        }),
        undefined,
        signal,
    );
}

/** Mark one as read. Answers with how many are still unread. */
export function markNotificationRead(id: string): Promise<{ unread: number }> {
    return request(NotificationController.read(id), {});
}

export function markAllNotificationsRead(): Promise<{ unread: number }> {
    return request(NotificationController.readAll(), {});
}
