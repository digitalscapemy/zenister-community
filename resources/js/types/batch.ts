/**
 * Batch mode: the JSON of `/{workspace}/batches…` (App\Http\Controllers\Posts\BatchController,
 * shaped by App\Batch\BatchPresenter). Times are ISO 8601 in UTC. A row's
 * `date` and `time` are wall clock values in the batch's `timezone`.
 */

import type { PostMediaFile } from './posts';

/** Mirrors `App\Enums\BatchStatus`. `ready` = rows can be edited and scheduled. */
export type BatchStatus = 'ready' | 'scheduling' | 'completed' | 'failed';

/**
 * Mirrors `App\Enums\BatchRowStatus`. `valid` = "Schedule" will take it;
 * `invalid` = fix it first; `queued` = waiting in a scheduling run;
 * `scheduled` = it became a post; `failed` = a run could not schedule it.
 */
export type BatchRowStatus =
    | 'valid'
    | 'invalid'
    | 'queued'
    | 'scheduled'
    | 'failed';

/** The grid column an issue belongs to. */
export type BatchField =
    | 'text'
    | 'date'
    | 'time'
    | 'channels'
    | 'media'
    | 'post_type'
    | 'title'
    | 'link';

export type BatchIssue = {
    /** `error` keeps the row from being scheduled; `warning` does not. */
    severity: 'error' | 'warning';
    code: string;
    field: BatchField;
    message: string;
    channel_id: string | null;
};

/** One entry of a row's media: a file of the library, or a link that is imported on scheduling. */
export type BatchRowMedia = {
    /** The media ID or the https link, as stored. */
    value: string;
    kind: 'file' | 'link';
    /** `null` for a link that is not imported yet, and for a file that is gone. */
    file: PostMediaFile | null;
};

export type BatchRow = {
    id: string;
    row_no: number;
    status: BatchRowStatus;
    text: string;
    /** As typed; `2026-12-01` once it reads as a day. */
    date: string;
    /** As typed; `09:00` once it reads as a time. */
    time: string;
    /** Empty = the batch's default channels. */
    channel_ids: string[];
    /** Names from an import that matched no channel. */
    unmatched_channels: string[];
    media: BatchRowMedia[];
    /** Empty = each channel's usual kind of post. */
    post_type: string;
    title: string;
    link: string;
    issues: BatchIssue[];
    /** The post this row became. */
    post_id: string | null;
};

/** What the ready rows use of the monthly allowance in one month. */
export type BatchQuotaMonth = {
    /** First day of the month, `2026-12-01`. */
    month: string;
    needed: number;
    /** `null` = unlimited. */
    remaining: number | null;
    allowed: number | null;
    /** How many posts do not fit. */
    over: number;
};

export type Batch = {
    id: string;
    name: string | null;
    source: 'csv' | 'paste' | 'grid';
    status: BatchStatus;
    status_label: string;
    /** The IANA timezone the rows' days and times are read in. */
    timezone: string;
    default_channel_ids: string[];
    /** Header of the import => the field it was read as. */
    columns: Record<string, string>;
    counts: {
        total: number;
        valid: number;
        invalid: number;
        queued: number;
        scheduled: number;
        failed: number;
    };
    /** The scheduling run that is going, or the one that stopped. */
    progress: { total: number; done: number; stalled: boolean } | null;
    error: string | null;
    /** `null` while a run is going. */
    quota: BatchQuotaMonth[] | null;
    author: { id: number; name: string } | null;
    can: { edit: boolean; schedule: boolean };
    max_rows: number;
    started_at: string | null;
    completed_at: string | null;
    created_at: string | null;
    updated_at: string | null;
};

/** One column of the CSV template (a page prop). */
export type BatchColumn = { name: string; help: string };

/** What an import did. */
export type BatchImportResult = {
    added: number;
    from_row_no: number;
    /** Header => field. */
    columns: Record<string, string>;
    /** Headers that were not understood. */
    ignored_columns: string[];
};

/** `POST /batches` and `POST /batches/{batch}/rows`. */
export type CreateBatchInput = {
    name?: string | null;
    source?: 'csv' | 'paste' | 'grid';
    csv?: string;
    /** That many empty rows. */
    blank?: number;
    timezone?: string;
    channel_ids?: string[];
};

/** The fields of a row that can be changed. */
export type BatchRowChanges = Partial<{
    text: string;
    date: string;
    time: string;
    channel_ids: string[];
    /** Media IDs and https links, in order. */
    media: string[];
    post_type: string;
    title: string;
    link: string;
}>;

export type BatchResponse = { batch: Batch };

export type BatchListResponse = { data: Batch[] };

export type BatchImportResponse = { batch: Batch; import: BatchImportResult };

/** `GET /batches/{batch}/rows?after=&limit=`. */
export type BatchRowsResponse = {
    data: BatchRow[];
    /** Pass as `after` for the next page; `null` = that was the last. */
    next_after: number | null;
};

/** `PATCH /batches/{batch}/rows`. `rows` is `null` after a change to more than 200 rows: read them again. */
export type BatchRowsUpdatedResponse = {
    batch: Batch;
    rows: BatchRow[] | null;
};

/**
 * Error bodies. 409 `invalid_state`; 402 `plan_limit_reached` (+ `months`,
 * with the message in `detail`); 422 `{ message, errors }`; 403 not allowed.
 */
export type BatchErrorResponse = {
    message?: string;
    detail?: string;
    code?: 'invalid_state' | 'plan_limit_reached';
    months?: {
        month: string;
        needed: number;
        remaining: number;
        allowed: number;
    }[];
    errors?: Record<string, string[]>;
};
