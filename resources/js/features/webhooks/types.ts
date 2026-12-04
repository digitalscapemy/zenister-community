/** Mirrors `App\Webhooks\WebhookPresenter`. */

export type WebhookStatus = 'enabled' | 'paused' | 'disabled';

export type WebhookDeliveryStatus =
    | 'pending'
    | 'succeeded'
    | 'failed'
    | 'exhausted';

export type WebhookDelivery = {
    id: string;
    webhook_id: string;
    /** `evt_...`: the `webhook-id` header. The same on a resend. */
    event_id: string;
    event_type: string;
    trigger: 'event' | 'test' | 'redelivery';
    status: WebhookDeliveryStatus;
    /** Attempts made so far. */
    attempt: number;
    response_status: number | null;
    response_body_preview: string | null;
    duration_ms: number | null;
    /** A network problem, when the endpoint gave no answer at all. */
    error: string | null;
    next_attempt_at: string | null;
    last_attempt_at: string | null;
    created_at: string;
};

export type WebhookEndpoint = {
    id: string;
    url: string;
    description: string | null;
    status: WebhookStatus;
    /** Why Zenister switched it off: `consecutive_failures` or `gone`. */
    disabled_reason: string | null;
    /** Event names, or `["*"]` for all of them. */
    events: string[];
    /** Only events about these channels; `null` = every channel. */
    channel_ids: string[] | null;
    /** False = a test endpoint: it only gets events of objects made with a test API key. */
    livemode: boolean;
    last_success_at: string | null;
    last_failure_at: string | null;
    consecutive_failures: number;
    /** Set while the secret before the last rotation still signs. */
    previous_secret_expires_at: string | null;
    created_at: string;
    updated_at: string;
    deliveries: WebhookDelivery[];
};

/** One event an endpoint can ask for. */
export type WebhookEventOption = {
    name: string;
    group: string;
    description: string;
    /** False for events of features that are not built yet. */
    live: boolean;
};

/** A connected channel an endpoint can be limited to. */
export type WebhookChannelOption = {
    id: string;
    platform: string;
    name: string;
    handle: string | null;
};

/** A signing secret that was just made: shown once. */
export type RevealedSecret = {
    endpointId: string;
    secret: string;
};
