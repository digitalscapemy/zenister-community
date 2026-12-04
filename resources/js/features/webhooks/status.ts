import type {
    WebhookDelivery,
    WebhookEndpoint,
} from '@/features/webhooks/types';

export type Tone = 'ok' | 'warn' | 'bad' | 'muted';

/** Text and dot colours for a tone. Classes, so Tailwind keeps the tokens. */
export const toneText: Record<Tone, string> = {
    ok: 'text-ok',
    warn: 'text-warn',
    bad: 'text-bad',
    muted: 'text-muted-foreground',
};

export const toneDot: Record<Tone, string> = {
    ok: 'bg-ok',
    warn: 'bg-warn',
    bad: 'bg-bad',
    muted: 'bg-muted-foreground',
};

type Chip = { label: string; tone: Tone; detail: string | null };

/** The status chip of an endpoint: what it says and why. Never colour alone. */
export function endpointState(endpoint: WebhookEndpoint): Chip {
    if (endpoint.status === 'disabled') {
        return {
            label: 'Switched off',
            tone: 'bad',
            detail:
                endpoint.disabled_reason === 'gone'
                    ? 'The address answered 410 Gone, so Zenister stopped sending to it.'
                    : 'Nothing got through for five days, so Zenister stopped sending to it.',
        };
    }

    if (endpoint.status === 'paused') {
        return {
            label: 'Paused',
            tone: 'muted',
            detail: 'Events that happen while it is paused are not sent later.',
        };
    }

    if (endpoint.consecutive_failures > 0) {
        return {
            label: 'Failing',
            tone: 'warn',
            detail: `The last ${endpoint.consecutive_failures} ${endpoint.consecutive_failures === 1 ? 'attempt' : 'attempts'} failed. Zenister keeps trying.`,
        };
    }

    return { label: 'Enabled', tone: 'ok', detail: null };
}

const problems: Record<string, string> = {
    timeout: 'No answer within 10 seconds',
    connection_failed: 'Could not connect',
    tls_error: 'Secure connection failed',
    dns_error: 'Address not found',
    blocked_address: 'Address points to a private network',
    endpoint_paused: 'Endpoint was paused',
    not_in_plan: 'Not sent: the plan has no webhooks',
    endpoint_disabled: 'Endpoint was switched off',
};

/** The status chip of one delivery. */
export function deliveryState(delivery: WebhookDelivery): Chip {
    const answer =
        delivery.error !== null
            ? (problems[delivery.error] ?? 'Could not be sent')
            : delivery.response_status !== null
              ? `Answered ${delivery.response_status}`
              : null;

    switch (delivery.status) {
        case 'succeeded':
            return { label: 'Delivered', tone: 'ok', detail: answer };
        case 'pending':
            return delivery.attempt === 0
                ? { label: 'Sending', tone: 'muted', detail: null }
                : { label: 'Retrying', tone: 'warn', detail: answer };
        case 'exhausted':
            return { label: 'Gave up', tone: 'bad', detail: answer };
        default:
            return { label: 'Failed', tone: 'bad', detail: answer };
    }
}

/** "post.published" and friends, or "All events". */
export function eventSummary(events: string[]): string {
    if (events.includes('*')) {
        return 'All events';
    }

    return `${events.length} ${events.length === 1 ? 'event' : 'events'}`;
}
