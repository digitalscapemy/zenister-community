/**
 * Posts: the JSON of `/{workspace}/posts…` (App\Http\Controllers\Posts\PostController,
 * shaped by App\Posts\PostPresenter). Times are ISO 8601 in UTC unless a name says "local".
 *
 * Send `Accept: application/json` (and no `X-Inertia` header) to get these
 * shapes. An Inertia form post to the same addresses goes back with a toast instead.
 */

import type { ChannelStatus } from './channels';
import type { MediaKind } from './media';

/** Derived from the targets; never set by hand. `partial` = some channels published, some failed. */
export type PostStatus =
    | 'draft'
    | 'scheduled'
    | 'publishing'
    | 'published'
    | 'partial'
    | 'failed';

/**
 * One channel's status, as shown to people. (The engine's `queued` arrives as
 * `scheduled` and `processing` as `publishing`.) "Held" is not a status: a held
 * target is `scheduled` with `held: true` and a `hold`.
 */
export type PostTargetStatus =
    | 'draft'
    | 'scheduled'
    | 'publishing'
    | 'retrying'
    | 'published'
    | 'failed'
    | 'removed';

/** Why a scheduled target waits instead of going out. */
export type PostHoldReason =
    | 'channel_reconnect_required'
    | 'channel_paused'
    | 'connector_disabled'
    /** The workspace's plan does not offer the platform: only a plan change ends it. */
    | 'connector_not_in_plan'
    /** The channel was paused because the workspace has more channels than its plan includes. */
    | 'channel_over_plan'
    /** The post is beyond the posts the plan includes for its month: only room in the plan ends it. */
    | 'plan_post_limit'
    | 'app_credentials'
    | 'rate_limited'
    /** Another post of the channel is going out, or just did: a wait of seconds (`until`). */
    | 'channel_busy'
    /** The channel reached its posts per hour or per day: goes out at `until`. */
    | 'channel_cap_reached';

/** Who has to act on an error. */
export type PostErrorClass = 'retry' | 'reconnect_required' | 'user_error';

/** A file of the media library, as embedded in a post. */
export type PostMediaFile = {
    id: string;
    kind: MediaKind;
    mime_type: string;
    size_bytes: number;
    width: number | null;
    height: number | null;
    duration_ms: number | null;
    /** The library's own alt text; `PostMediaRef.alt_text` wins when set. */
    alt_text: string | null;
    /** False = still being processed; the post cannot be scheduled yet. */
    ready: boolean;
    name: string | null;
    /** Short-lived address of the file. */
    url: string;
    thumbnail_url: string | null;
};

/** One attached file, in order. */
export type PostMediaRef = {
    media_id: string;
    alt_text: string | null;
    position: number;
    /** `null` = the file is gone from the media library. */
    file: PostMediaFile | null;
};

/** A follow-up part of a thread (the post itself is the first part). */
export type PostChainPart = {
    text: string;
    media: PostMediaRef[];
};

/**
 * What happens on each channel once the post is published there. A channel
 * whose platform cannot do one of these is skipped for it
 * (`ComposerChannel.features.after_publish`). `delete_after.at` without an
 * offset is wall time in the workspace's timezone.
 */
export type PostAfterPublish = {
    first_comment?: { text: string };
    repost_after_hours?: number;
    delete_after?: { at?: string; days?: number };
};

export type PostAfterPublishAction = 'first_comment' | 'repost' | 'delete';

/**
 * How one after-publish action went on one channel. There is one per action
 * the post asked for, from the moment the channel is published.
 */
export type PostAfterPublishRun = {
    id: string;
    action: PostAfterPublishAction;
    /** "First comment", "Post again", "Delete later". */
    label: string;
    /** `running` = on its way; `waiting` = its time has not come, or it is tried again at `until`; `skipped` = this channel cannot do it. */
    status: 'waiting' | 'running' | 'done' | 'failed' | 'skipped';
    /** Why it failed or was skipped; while waiting to be tried again, what the platform said. */
    message: string | null;
    /** Set while `waiting`. */
    until: string | null;
    finished_at: string | null;
    /** `retry`: `POST /posts/{post}/targets/{target}/after-publish/{run}/retry`. */
    can: { retry: boolean };
};

export type PostTargetHold = {
    reason: PostHoldReason;
    /** One sentence for the person, naming the channel. */
    message: string;
    since: string | null;
    /** When it is looked at again. `null` = until the channel is publishable again, or the plan has room. */
    until: string | null;
};

export type PostTargetError = {
    class: PostErrorClass;
    /** `platform_unavailable`, `network_timeout`, `platform_rate_limited`, `content_rejected`, `media_rejected`, `duplicate_content`, `feature_not_available`, `unknown_platform_error`, `internal_error`, `media_processing_timeout`, `token_revoked`, ... */
    code: string | null;
    /** One sentence for the person. */
    message: string | null;
    platform_code: string | null;
    platform_message: string | null;
    occurred_at: string | null;
};

export type PostTargetChannel = {
    id: string;
    platform: string;
    name: string;
    handle: string | null;
    avatar_url: string | null;
    /** `disconnected` only on old posts. */
    status: ChannelStatus | 'disconnected';
};

/** A post for one channel. */
export type PostTarget = {
    id: string;
    post_id: string;
    channel_id: string;
    channel: PostTargetChannel;
    platform: string;
    /** A key of the platform's post types (`feed`, `article`, ...). */
    post_type: string;
    status: PostTargetStatus;
    status_label: string;
    held: boolean;
    hold: PostTargetHold | null;
    /** This channel's own caption; `null` = the post's text. */
    text: string | null;
    /** This channel's own media; `null` = the post's media; `[]` = none for this channel. */
    media: PostMediaRef[] | null;
    /** Platform options. Always an object. */
    options: Record<string, unknown>;
    scheduled_at: string | null;
    /** True = this channel has its own time, apart from the post's. */
    has_time_override: boolean;
    /** The queue slot this channel sits in; `null` when it has a time of its own. */
    slot_at: string | null;
    published_at: string | null;
    platform_post_id: string | null;
    /** Where the post is on the platform. */
    permalink: string | null;
    attempts: number;
    /** Set while `retrying`, while the platform processes media, or while held until a known time. */
    next_attempt_at: string | null;
    /** Set while retrying, when failed, and when held for a reconnect. */
    error: PostTargetError | null;
    /** The first comment, repost and delete later of this channel. Empty until it is published, and when nothing was asked for. */
    after_publish: PostAfterPublishRun[];
    can: { retry: boolean };
};

/** What the signed-in member may do with a post right now. */
export type PostAbilities = {
    /** Edit content and channels (`PUT`). False while publishing and once everything went out. */
    update: boolean;
    /** There are draft channels to schedule. */
    schedule: boolean;
    /** There are scheduled channels to move. */
    reschedule: boolean;
    publish_now: boolean;
    /** "Move to draft": scheduled and failed channels go back to draft. */
    unschedule: boolean;
    /** At least one channel failed; see `targets[].can.retry` for which. */
    retry: boolean;
    duplicate: boolean;
    delete: boolean;
};

export type Post = {
    id: string;
    status: PostStatus;
    status_label: string;
    /** At least one channel is held. */
    held: boolean;
    text: string | null;
    media: PostMediaRef[];
    /** Follow-up parts of a thread. Empty = a single post. */
    chain: PostChainPart[];
    after_publish: PostAfterPublish | null;
    schedule: {
        mode: 'draft' | 'now' | 'at' | 'queue';
        at: string | null;
        /** The IANA timezone the time was picked in. */
        timezone: string | null;
    };
    /** Earliest channel time; `null` for a draft. */
    scheduled_at: string | null;
    published_at: string | null;
    /** What lists are sorted by: scheduled, else published, else created. */
    sort_at: string | null;
    author: { id: number; name: string } | null;
    origin: string;
    /** Send it back with a save; a stale one is refused with 409 `stale_revision`. */
    revision: number;
    /** Set when the post is one occurrence of a repeating post. */
    series: PostOccurrenceSeries | null;
    targets: PostTarget[];
    can: PostAbilities;
    created_at: string | null;
    updated_at: string | null;
};

/* ----------------------------------------------------------------------------
 | Repeating posts (series) and queue slots
 * ------------------------------------------------------------------------- */

export type SeriesFrequency = 'daily' | 'weekly' | 'monthly';

/** How a repeating post ends. `at` is a day (`YYYY-MM-DD`), included. */
export type SeriesEnds =
    | { type: 'never' }
    | { type: 'after_count'; count: number }
    | { type: 'on_date'; at: string };

/** The `repeat` part of `POST /posts/{post}/repeat`, and of `PATCH /series/{series}`. */
export type RepeatInput = {
    frequency: SeriesFrequency;
    /** Every N days, weeks or months. Default 1. */
    interval?: number;
    /** Weekly only: 1 (Monday) to 7 (Sunday). Empty = the weekday of the first post. */
    weekdays?: number[];
    ends?: SeriesEnds;
};

/** A repeating post's rule. Occurrences are ordinary posts with `series` set. */
export type PostSeriesData = {
    id: string;
    status: 'active' | 'paused' | 'ended';
    /** "Weekly on Mon, Thu at 09:00" */
    summary: string;
    frequency: SeriesFrequency;
    interval: number;
    weekdays: number[];
    month_day: number | null;
    /** `HH:mm` in `timezone`. */
    time: string;
    timezone: string;
    starts_on: string;
    ends: {
        type: 'never' | 'after_count' | 'on_date';
        count: number | null;
        at: string | null;
    };
    occurrences_created: number;
    next_run_at: string | null;
    can: { update: boolean; stop: boolean };
    created_at: string | null;
    updated_at: string | null;
};

export type PostOccurrenceSeries = PostSeriesData & {
    /** Which occurrence this post is; stays the same when the post is moved. */
    occurrence_at: string | null;
    /** Edited, moved or unscheduled by hand: changes to the series leave it alone. */
    detached: boolean;
};

/** `POST /posts/{post}/repeat` (201). */
export type RepeatPostInput = SchedulePostInput & { repeat: RepeatInput };
export type RepeatPostResponse = { post: Post; series: PostSeriesData };

/**
 * `PATCH /series/{series}`: changes future occurrences nobody touched by
 * hand. `from_post_id` takes that occurrence's content as the new template.
 */
export type UpdateSeriesInput = Partial<RepeatInput> & {
    time?: string;
    from_post_id?: string;
    status?: 'active' | 'paused';
};

/** `GET`/`PATCH`/`DELETE /series/{series}`. `DELETE` stops the series. */
export type SeriesResponse = { series: PostSeriesData };

/** One weekly queue slot: 1 (Monday) to 7 (Sunday), `HH:mm` in the workspace's timezone. */
export type QueueSlot = { weekday: number; time: string };

/** A free slot: the instant, and the same in the workspace's timezone. */
export type QueueSlotTime = { at: string; local_time: string };

/** `GET`/`PUT /channels/{channel}/queue-slots`. `PUT` takes `{ slots }` and replaces them all. */
export type ChannelQueue = {
    channel_id: string;
    timezone: string;
    slots: QueueSlot[];
    /** Posts waiting in this channel's queue. */
    waiting: number;
    /** The next free slots. */
    next: QueueSlotTime[];
    can: { update: boolean };
};

/**
 * `GET /channels/queue/preview?channels=a,b`: the slot a post added to each
 * channel's queue now would get. Without `channels`: every connected channel.
 */
export type QueuePreview = {
    timezone: string;
    data: {
        channel_id: string;
        /** Weekly slots set up; 0 = "Add to queue" is refused for this channel. */
        slots: number;
        next: QueueSlotTime | null;
    }[];
};

/** A post on the calendar, with its day and time in the calendar's timezone. */
export type CalendarPost = Post & {
    /** `YYYY-MM-DD` */
    local_date: string | null;
    /** `HH:mm` */
    local_time: string | null;
};

/* ----------------------------------------------------------------------------
 | Validation ("preflight")
 * ------------------------------------------------------------------------- */

/**
 * `error` blocks scheduling; `warning` does not. Codes: `targets_required`,
 * `too_many_parts`, `text_required`, `text_too_long`, `media_required`,
 * `too_many_media`, `media_not_found`, `media_not_ready`, `media_too_large`,
 * `media_type_not_supported`, `feature_not_available`, `thread_not_supported`,
 * `post_type_not_supported`, `channel_reconnect_required`, `channel_paused`
 * (warning), `channel_disconnected`, `connector_disabled`,
 * `connector_not_in_plan` (warning).
 */
export type PostIssue = {
    /** `null` (with `channel_id`) = about the post as a whole. */
    target_id: string | null;
    channel_id: string | null;
    severity: 'error' | 'warning';
    code: string;
    /** `text`, `media`, `media.N`, `chain`, `chain.N.text`, `chain.N.media`, `chain.N.media.M`, `channel`, `post_type`, `targets`. `chain.N` counts follow-up parts from 0. */
    field: string;
    message: string;
    /** Set when the problem is a number (characters, files). */
    limit: number | null;
    actual: number | null;
};

export type PostChannelLimits = {
    /** `null` = no practical limit. Already includes the account's own limit. */
    text_max: number | null;
    /** How the platform counts text. `weighted` = X's count (`weightedLength` in `@/lib/weighted-text`). */
    count_by: 'chars' | 'graphemes' | 'bytes' | 'weighted';
    text_required: boolean;
    media_min: number;
    /** 0 = this channel cannot take media yet. */
    media_max: number;
    /** Whether a thread (`chain`) can be published to it. */
    thread: boolean;
    thread_max_parts: number;
};

export type PostChannelValidation = {
    target_id: string;
    channel_id: string;
    platform: string;
    post_type: string;
    /** False = publishing is off for the platform, or the channel is not active. */
    publishable: boolean;
    /** Length of the text this channel would publish, counted its way. */
    text_length: number;
    /** `null` = the platform has no such post type. */
    limits: PostChannelLimits | null;
    issues: PostIssue[];
};

export type PostValidation = {
    /** No issue with severity `error`. */
    valid: boolean;
    issues: PostIssue[];
    /** One entry per channel that has not gone out yet. */
    channels: PostChannelValidation[];
};

/* ----------------------------------------------------------------------------
 | Requests
 * ------------------------------------------------------------------------- */

export type PostMediaInput = { media_id: string; alt_text?: string | null };

export type PostTargetInput = {
    channel_id: string;
    /** Own caption; omit or `null` for the post's text. */
    text?: string | null;
    /** Own media; omit or `null` for the post's media; `[]` for none. */
    media?: PostMediaInput[] | null;
    options?: Record<string, unknown> | null;
    post_type?: string | null;
    /** This channel's own time (draft channels only), read in `timezone`. */
    scheduled_at?: string | null;
};

/**
 * `POST /posts` and `PUT /posts/{post}`. Every key is optional and a key that
 * is absent leaves that part alone. `targets`, when sent, replaces the list of
 * channels that have not gone out (matched by `channel_id`).
 */
export type SavePostInput = {
    text?: string | null;
    media?: PostMediaInput[];
    chain?: { text: string; media?: PostMediaInput[] }[];
    after_publish?: PostAfterPublish | null;
    targets?: PostTargetInput[];
    timezone?: string | null;
    revision?: number | null;
};

/**
 * `POST /posts/{post}/schedule` and `/reschedule`. `at` is a wall clock time in
 * `timezone` (`2026-12-01T09:00`) or an exact instant (`2026-12-01T01:00:00Z`).
 * `timezone` defaults to the workspace's. `target_id` (reschedule only) moves
 * one channel.
 */
export type SchedulePostInput = {
    at: string;
    timezone?: string | null;
    target_id?: string | null;
};

/** Query of `GET /posts`. Lists may be `a,b` or repeated `key[]=`. */
export type PostListQuery = {
    /** `scheduled` includes publishing; `failed` and `published` both include partly failed. */
    status?: PostListStatus[] | string;
    channel?: string[] | string;
    author?: number;
    q?: string;
    /** `YYYY-MM-DD`, inclusive, in `timezone`. */
    from?: string;
    to?: string;
    /** With a date range: also drafts that have no time yet. */
    undated?: boolean;
    timezone?: string;
    /** 1 to 100, default 30. */
    limit?: number;
    /** Default `desc` (newest first). */
    order?: 'asc' | 'desc';
    cursor?: string;
};

export type PostListStatus =
    | 'draft'
    | 'scheduled'
    | 'published'
    | 'failed'
    | 'held';

/* ----------------------------------------------------------------------------
 | Responses
 * ------------------------------------------------------------------------- */

/** `GET /posts/{post}`, `POST /posts` (201), `PUT /posts/{post}`. */
export type PostSavedResponse = {
    post: Post;
    validation: PostValidation;
};

/** `schedule`, `reschedule`, `publish`, `unschedule`, `duplicate` (201), `targets/{target}/retry`, `targets/{target}/after-publish/{run}/retry`. */
export type PostResponse = { post: Post };

/** `POST /posts/{post}/validate`. */
export type PostValidationResponse = { validation: PostValidation };

/** `GET /posts`. */
export type PostListResponse = {
    data: Post[];
    next_cursor: string | null;
    prev_cursor: string | null;
    /** How many posts each status chip would show with the other filters applied. */
    counts: Record<'all' | PostListStatus, number>;
    timezone: string;
};

/** `GET /posts/calendar?from=YYYY-MM-DD&to=YYYY-MM-DD` (at most 62 days). */
export type PostCalendarResponse = {
    from: string;
    to: string;
    timezone: string;
    /** More than 1000 posts in the range; only the first 1000 are returned. */
    truncated: boolean;
    data: CalendarPost[];
};

export type ComposerPostType = {
    key: string;
    label: string;
    text_max: number | null;
    count_by: 'chars' | 'graphemes' | 'bytes' | 'weighted';
    text_required: boolean;
    media_min: number;
    media_max: number;
};

/**
 * One platform option of a post for a channel (`targets[].options[name]`),
 * as a connector's manifest lists it (`options` of `Manifest::toArray()`).
 * The connector checks the values when the post is validated; problems come
 * back as issues with `field` = `options.<name>` and the codes
 * `option_required` or `option_invalid`.
 */
export type ConnectorOptionField = {
    name: string;
    label: string;
    /** `resource` = pick one item of the channel's `resource` listing (a Pinterest board), stored by its `id`. `tags` = a list of strings. */
    type:
        | 'text'
        | 'textarea'
        | 'url'
        | 'number'
        | 'boolean'
        | 'datetime'
        | 'select'
        | 'tags'
        | 'resource';
    required: boolean;
    /** Longest text in characters, or most tags. */
    max: number | null;
    /** For `select`. */
    choices: { value: string; label: string }[];
    /** For `resource`: the kind to list (`boards`, `board_sections`). */
    resource: string | null;
    /** Another option whose value is sent along when listing the resource (`board_id` for sections). */
    depends_on: string | null;
    help: string | null;
};

export type ComposerChannel = PostTargetChannel & {
    platform_name: string;
    /** False = scheduling to it is refused (publishing is off, or it needs a reconnect). */
    can_publish: boolean;
    features: {
        thread: boolean;
        /** Which after-publish actions the platform can carry out. */
        after_publish: {
            first_comment: boolean;
            repost: boolean;
            delete: boolean;
        };
    };
    /** Empty when publishing to the platform is off. The first is the default. */
    post_types: ComposerPostType[];
    /** What can be set per post on this channel. Empty when there is nothing, or publishing is off. */
    options: ConnectorOptionField[];
};

/** One choice of a `resource` option (a board, a category). */
export type ChannelResourceItem = { id: string; name: string };

/**
 * `GET /channels/{channel}/resources/{kind}`. The option the kind depends on
 * goes in the query (`?board_id=`); without it the list is empty. Errors are
 * `{ message, code }` with 422 (the value sent along is no good) or 424 (the
 * platform refused; `code` = `channel_reconnect_required` or `platform_error`).
 */
export type ChannelResourcesResponse = { data: ChannelResourceItem[] };

/** `GET /posts/composer`. */
export type ComposerData = {
    /** The workspace's IANA timezone. */
    timezone: string;
    can: { draft: boolean; publish: boolean };
    posts_per_month: {
        used: number;
        /** `null` = unlimited. */
        allowed: number | null;
        remaining: number | null;
    };
    /** Most posts in one thread, the first included. */
    max_thread_parts: number;
    channels: ComposerChannel[];
};

/**
 * Error bodies. 409: `invalid_state`, `stale_revision` (+ `revision`),
 * `channel_reconnect_required` (+ `channel_id`). 422: `preflight_failed`
 * (+ `validation`); a malformed body is Laravel's `{ message, errors }`.
 * 402: `plan_limit_reached` (+ `limit`, `used`, `allowed`). 403: not allowed.
 */
export type PostErrorResponse = {
    message: string;
    code?:
        | 'invalid_state'
        | 'stale_revision'
        | 'channel_reconnect_required'
        | 'preflight_failed'
        | 'plan_limit_reached'
        /** 409 from "Add to queue" (+ `channel_ids`): a channel has no slots, or none free. */
        | 'no_queue_slots';
    validation?: PostValidation;
    revision?: number;
    channel_id?: string;
    channel_ids?: string[];
    limit?: string;
    used?: number;
    allowed?: number;
    /** Field errors of a malformed body (422 without `code`). */
    errors?: Record<string, string[]>;
};
