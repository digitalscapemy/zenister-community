/**
 * The Inbox: the page props of `/{workspace}/inbox` (App\Http\Controllers\Inbox\InboxPageController)
 * and the JSON of `/{workspace}/inbox/…` (shaped by App\Inbox\InboxPresenter).
 * Times are ISO 8601 in UTC.
 */

/** Mirrors `App\Connectors\Inbox\InboxKind`. */
export type InboxKind = 'comment' | 'dm' | 'review' | 'mention';

/** Mirrors `App\Inbox\ThreadStatus`. */
export type ThreadStatus = 'open' | 'done';

/**
 * Where a conversation is listed. Mirrors `App\Inbox\ThreadQueries`: a
 * snoozed conversation still has the status `open`, but is out of the Open
 * list until its time.
 */
export type ThreadPlace = 'open' | 'snoozed' | 'done';

/** What can be done to many conversations at once. Mirrors `BulkUpdateThreads`. */
export type BulkAction = 'done' | 'open' | 'assign' | 'read' | 'snooze';

/** Something that came in with a message. Mirrors `InboxPresenter::attachments()`. */
export type InboxAttachment = {
    type: 'image' | 'video' | 'audio' | 'file';
    url: string;
    name: string | null;
    /** A still of a video, when the platform gave one. */
    preview_url: string | null;
};

/** What a platform allows in a conversation. Mirrors `InboxManifest`. */
export type InboxCapability = 'reply' | 'like' | 'hide' | 'delete';

/** Mirrors `App\Connectors\Inbox\InboxAction`. */
export type MessageAction = 'like' | 'unlike' | 'hide' | 'unhide' | 'delete';

export type InboxPerson = {
    name: string | null;
    handle: string | null;
    avatar_url: string | null;
    profile_url: string | null;
};

export type InboxChannelRef = {
    id: string;
    platform: string;
    name: string;
    handle: string | null;
    avatar_url: string | null;
};

export type InboxMember = { id: number; name: string };

/** A connected channel, with whether its inbox works. */
export type InboxChannel = InboxChannelRef & {
    /** `reconnect`: connected without the inbox permissions (or needs a reconnect anyway). `none`: the platform has no inbox. */
    inbox: 'ready' | 'reconnect' | 'none';
    kinds: InboxKind[];
};

export type InboxPlatform = {
    platform: string;
    name: string;
    kinds: InboxKind[];
};

export type InboxPageProps = {
    /** The plan has no inbox: nothing else is sent. */
    locked: boolean;
    /** Where the workspace's plan is changed; sent with `locked`. */
    upgradeUrl?: string;
    channels?: InboxChannel[];
    platforms?: InboxPlatform[];
    members?: InboxMember[];
    me?: number;
    initialThread?: string | null;
};

/** A row of the thread list. */
export type InboxThread = {
    id: string;
    kind: InboxKind;
    platform: string;
    status: ThreadStatus;
    /** Set while the conversation is put away. */
    snoozed_until: string | null;
    /** Its snooze ran out and nobody has opened it since. */
    back_from_snooze: boolean;
    unread: boolean;
    unread_count: number;
    message_count: number;
    participant: InboxPerson;
    /** Reviews only: 1 to 5. */
    rating: number | null;
    last_message_preview: string | null;
    last_message_at: string;
    external_url: string | null;
    channel: InboxChannelRef;
    assignee: InboxMember | null;
};

/** The open conversation. */
export type InboxThreadDetail = InboxThread & {
    /** The post a comment is on. `post_id` is set when it was published from Zenister. */
    subject: {
        post_id: string | null;
        url: string | null;
        excerpt: string | null;
    } | null;
    actions: InboxCapability[];
    can_reply: boolean;
    reply_blocked: { code: string; message: string } | null;
    reply_max: number | null;
    reply_window_ends_at: string | null;
    platform_name: string;
};

export type InboxMessage = {
    id: string;
    type: 'inbound' | 'outbound' | 'note';
    text: string;
    attachments: InboxAttachment[];
    author: InboxPerson & { member: boolean };
    status: 'received' | 'sending' | 'sent' | 'failed';
    error: {
        class: string | null;
        code: string | null;
        message: string | null;
    } | null;
    /** Why a like, hide or delete was refused by the platform. */
    action_error: string | null;
    hidden: boolean;
    liked: boolean;
    removed: boolean;
    is_reply: boolean;
    external_url: string | null;
    actions: Exclude<InboxCapability, 'reply'>[];
    sent_at: string;
};

export type SavedReply = {
    id: string;
    title: string;
    body: string;
    usage_count: number;
};

export type ThreadListResponse = {
    data: InboxThread[];
    next: string | null;
    counts: { open: number; unread: number; mine: number; snoozed: number };
    /** When the channels were last asked for new items; null before the first pull. */
    checked_at: string | null;
};

export type ThreadResponse = {
    thread: InboxThreadDetail;
    messages: InboxMessage[];
    participant_threads: number;
};

export type BulkResponse = {
    /** The conversations that were changed, as they are now. */
    data: InboxThread[];
    /** Conversation ID => why it could not be changed. */
    failed: Record<string, string>;
    counts: ThreadListResponse['counts'];
};

export type ThreadFilters = {
    status: ThreadPlace;
    kind: InboxKind | 'all';
    channel: string | null;
    assignee: 'anyone' | 'me' | 'none';
    unread: boolean;
    q: string;
};
