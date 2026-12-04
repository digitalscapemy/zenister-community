/** What the Flows page gets from App\Flows\FlowPresenter and App\Flows\FlowCatalog. */

export type FlowStatus = 'active' | 'paused' | 'errored';

export type TriggerKind =
    | 'source_item_found'
    | 'post_published'
    | 'post_failed'
    | 'message_keyword_matched';

export type ActionKind =
    | 'create_post'
    | 'add_first_comment'
    | 'repost_after'
    | 'delete_after'
    | 'send_webhook'
    | 'notify'
    | 'reply_comment'
    | 'send_dm';

export type ConditionKind =
    | 'channel'
    | 'platform'
    | 'text'
    | 'item_field'
    | 'has_image'
    | 'time';

/** What people see of a run: waiting and pending both show as running. */
export type RunStatus = 'running' | 'succeeded' | 'failed' | 'skipped';

export type FlowTrigger = {
    type: TriggerKind;
    config: {
        source_id?: string | null;
        channel_ids?: string[];
        kinds?: ('comment' | 'dm')[];
        keywords?: string[];
        match?: 'any' | 'all';
    };
};

export type TimeWindow = { days: number[]; from: string; to: string };

export type FlowCondition = {
    type: ConditionKind;
    operator: string;
    value: string | string[] | boolean | TimeWindow;
    /** For `item_field`: title, summary, author or link. */
    field?: string;
};

export type FlowAction = {
    type: ActionKind;
    /** "Wait first", in minutes. */
    delay_minutes: number;
    config: {
        mode?: 'draft' | 'queue' | 'offset';
        offset_minutes?: number;
        channel_ids?: string[];
        text_template?: string;
        include_image?: boolean;
        text?: string;
        hours?: number;
        at?: string;
        url?: string;
        audience?: 'creator' | 'admins' | 'everyone';
        channels?: ('in_app' | 'email')[];
        message?: string;
    };
};

export type Flow = {
    id: string;
    name: string;
    status: FlowStatus;
    recipe_key: string | null;
    trigger: FlowTrigger;
    conditions: FlowCondition[];
    actions: FlowAction[];
    needs_inbox: boolean;
    run_count: number;
    runs_this_week: number;
    last_run_at: string | null;
    last_run_status: RunStatus | null;
    paused_reason: string | null;
    /**
     * The member it writes posts and answers people as. `stand_in` when the
     * member it was given left the workspace or may no longer manage flows.
     */
    acts_as: { id: number; name: string; stand_in: boolean } | null;
    /** Only for members who may manage flows. */
    signing_secret: string | null;
    created_at: string | null;
    updated_at: string | null;
};

export type FlowRunStep = {
    index: number;
    type: ActionKind | null;
    status: 'pending' | 'waiting' | 'running' | 'succeeded' | 'failed';
    output: Record<string, unknown>;
    error: { code: string; message: string } | null;
    wait_until: string | null;
    started_at: string | null;
    finished_at: string | null;
};

export type FlowRun = {
    id: string;
    flow_id: string;
    status: RunStatus;
    /** Running, but only because an action waits for its time. */
    waiting: boolean;
    /** Not started yet: the flow ran as often as it may this hour, and this run waits for a free place. */
    held: boolean;
    /** Started with "Test run". `dry` = nothing was sent anywhere. */
    test: {
        dry: boolean;
        /** What it was run with: the last real trigger, the newest real thing, or made-up data. */
        from: 'recent' | 'latest' | 'sample';
        /** A condition of the flow that would have held a real run back. */
        unmet_condition: string | null;
    } | null;
    /** How often "Retry" was pressed on it. */
    retries: number;
    trigger: { type: TriggerKind | null; summary: string };
    steps: FlowRunStep[];
    error: string | null;
    resume_at: string | null;
    started_at: string | null;
    finished_at: string | null;
    created_at: string | null;
};

export type FlowRunsResponse = {
    data: FlowRun[];
    shown: number;
    total: number;
};

export type FlowSourceItem = {
    id: string;
    title: string;
    url: string | null;
    image_url: string | null;
    published_at: string | null;
};

export type FlowSource = {
    id: string;
    url: string;
    title: string;
    site_url: string | null;
    status: 'active' | 'failing';
    interval_minutes: number;
    last_checked_at: string | null;
    next_check_at: string | null;
    last_item_at: string | null;
    error: string | null;
    /** Names of the flows that listen to the feed. */
    used_by: string[];
    items: FlowSourceItem[];
    created_at: string | null;
};

export type FlowChannel = {
    id: string;
    name: string;
    handle: string | null;
    platform: string;
    avatar_url: string | null;
};

export type CatalogTrigger = {
    type: TriggerKind;
    label: string;
    description: string;
    has_channel: boolean;
    needs_inbox: boolean;
    available: boolean;
    variables: { name: string; description: string }[];
};

export type CatalogCondition = {
    type: ConditionKind;
    label: string;
    operators: string[];
    triggers: TriggerKind[];
};

export type CatalogAction = {
    type: ActionKind;
    label: string;
    description: string;
    triggers: TriggerKind[];
    needs_inbox: boolean;
    available: boolean;
};

export type FlowRecipe = {
    key: string;
    name: string;
    description: string;
    /** What is left for the member to fill in. */
    fill: string[];
    needs_inbox: boolean;
    available: boolean;
    trigger: FlowTrigger;
    conditions: FlowCondition[];
    actions: FlowAction[];
};

export type FlowCatalog = {
    triggers: CatalogTrigger[];
    conditions: CatalogCondition[];
    actions: CatalogAction[];
    recipes: FlowRecipe[];
    /** False when this build has no Inbox, or the workspace's plan does not include it. */
    inbox_available: boolean;
    /** Why not, in a sentence. */
    inbox_refusal: string | null;
};

/** A member a flow can act as: someone who may manage flows. */
export type FlowMember = { id: number; name: string };

/** What the builder edits and sends. */
export type FlowDraft = {
    id: string | null;
    name: string;
    recipe_key: string | null;
    enabled: boolean;
    /** `null` = whoever saves a new flow, or leave an existing one as it is. */
    acts_as: number | null;
    trigger: FlowTrigger;
    conditions: FlowCondition[];
    actions: FlowAction[];
};

export type FlowLimit = { used: number; allowed: number | null };
