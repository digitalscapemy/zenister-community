/** One row of the notification panel, as `GET /notifications` sends it. */
export type NotificationItem = {
    id: string;
    /** `post_failed`, `channel_reconnect`, ... or `other` for a row from before kinds existed. */
    kind: string;
    title: string;
    body: string | null;
    /** A path on this site, or null when there is nothing to open (or the workspace was left). */
    url: string | null;
    /** The workspace it belongs to; null for account-wide notices. */
    workspace: { name: string; slug: string } | null;
    read: boolean;
    created_at: string | null;
};

export type NotificationPage = {
    data: NotificationItem[];
    /** Cursor of the next (older) page, or null on the last one. */
    next: string | null;
    unread: number;
};

/** One kind on the Settings, Notifications screen. */
export type NotificationKindPreference = {
    kind: string;
    group: string;
    label: string;
    description: string;
    has_in_app: boolean;
    has_email: boolean;
    /** Billing-critical and account email: always sent. */
    email_locked: boolean;
    in_app: boolean;
    email: boolean;
};
