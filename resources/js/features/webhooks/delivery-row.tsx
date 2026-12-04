import { ChevronDown, RotateCw } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { timeAgo } from '@/features/channels/status';
import { deliveryState, toneDot, toneText } from '@/features/webhooks/status';
import type { WebhookDelivery } from '@/features/webhooks/types';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';

type Props = {
    delivery: WebhookDelivery;
    now: number;
    /** Whether the member may resend, and the endpoint can receive. */
    canResend: boolean;
    busy: boolean;
    onResend: (delivery: WebhookDelivery) => void;
};

const triggers: Record<WebhookDelivery['trigger'], string | null> = {
    event: null,
    test: 'Test',
    redelivery: 'Resent',
};

/** One line of the delivery log. Opens to show what the endpoint answered. */
export function DeliveryRow({
    delivery,
    now,
    canResend,
    busy,
    onResend,
}: Props) {
    const [open, setOpen] = useState(false);
    const state = deliveryState(delivery);
    const trigger = triggers[delivery.trigger];
    const finished = delivery.status !== 'pending';

    return (
        <li
            data-test="webhook-delivery"
            data-status={delivery.status}
            className="rounded-2xl border border-white/10 bg-panel-2"
        >
            <div className="flex items-center gap-2 p-2 pl-4">
                <button
                    type="button"
                    aria-expanded={open}
                    onClick={() => setOpen(!open)}
                    className="flex min-w-0 flex-1 flex-col gap-x-4 gap-y-1 rounded-xl py-1.5 text-left outline-none focus-visible:ring-2 focus-visible:ring-foreground sm:flex-row sm:items-center"
                >
                    <span
                        className={cn(
                            'inline-flex shrink-0 items-center gap-2 text-sm font-semibold sm:w-28',
                            toneText[state.tone],
                        )}
                    >
                        <span
                            aria-hidden
                            className={cn(
                                'size-2 rounded-full',
                                toneDot[state.tone],
                            )}
                        />
                        {state.label}
                    </span>
                    <span className="flex min-w-0 flex-1 flex-wrap items-center gap-x-2 gap-y-1">
                        <span className="truncate font-mono text-sm font-semibold">
                            {delivery.event_type}
                        </span>
                        {trigger && (
                            <span className="rounded-full border border-white/15 px-2 py-0.5 text-[11px] font-semibold text-muted-foreground">
                                {trigger}
                            </span>
                        )}
                    </span>
                    <span className="shrink-0 text-sm text-muted-foreground">
                        {state.detail ? `${state.detail} · ` : ''}
                        {timeAgo(delivery.created_at, now)}
                    </span>
                    <ChevronDown
                        aria-hidden
                        className={cn(
                            'hidden size-4 shrink-0 text-muted-foreground transition-transform sm:block',
                            open && 'rotate-180',
                        )}
                    />
                </button>

                {canResend && finished && (
                    <Button
                        variant="outline"
                        size="sm"
                        data-test="webhook-resend"
                        disabled={busy}
                        onClick={() => onResend(delivery)}
                    >
                        <RotateCw /> Resend
                    </Button>
                )}
            </div>

            <AnimatePresence initial={false}>
                {open && (
                    <motion.div
                        initial={{ height: 0, opacity: 0 }}
                        animate={{ height: 'auto', opacity: 1 }}
                        exit={{ height: 0, opacity: 0 }}
                        transition={ease}
                        className="overflow-hidden"
                    >
                        <dl className="grid gap-x-6 gap-y-3 border-t border-white/10 p-4 text-sm sm:grid-cols-2">
                            <Detail label="Event ID">
                                <span className="font-mono break-all">
                                    {delivery.event_id}
                                </span>
                            </Detail>
                            <Detail label="Attempts">
                                {delivery.attempt} of 8
                                {delivery.duration_ms !== null &&
                                    ` · last took ${delivery.duration_ms} ms`}
                            </Detail>
                            {delivery.next_attempt_at && (
                                <Detail label="Next attempt">
                                    {timeAgo(delivery.next_attempt_at, now)}
                                </Detail>
                            )}
                            <div className="sm:col-span-2">
                                <Detail label="Answer">
                                    {delivery.response_body_preview ? (
                                        <pre className="mt-1 max-h-40 overflow-auto rounded-xl bg-background/60 p-3 font-mono text-[13px] break-all whitespace-pre-wrap">
                                            {delivery.response_body_preview}
                                        </pre>
                                    ) : (
                                        <span className="text-muted-foreground">
                                            {delivery.response_status === null
                                                ? 'The endpoint gave no answer.'
                                                : 'The answer had no body.'}
                                        </span>
                                    )}
                                </Detail>
                            </div>
                        </dl>
                    </motion.div>
                )}
            </AnimatePresence>
        </li>
    );
}

function Detail({
    label,
    children,
}: {
    label: string;
    children: React.ReactNode;
}) {
    return (
        <div className="min-w-0">
            <dt className="text-[13px] font-semibold text-muted-foreground">
                {label}
            </dt>
            <dd className="mt-0.5">{children}</dd>
        </div>
    );
}
