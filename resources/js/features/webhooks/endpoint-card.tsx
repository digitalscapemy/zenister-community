import {
    ChevronDown,
    KeyRound,
    MoreHorizontal,
    Pause,
    Pencil,
    Play,
    Send,
    Trash2,
} from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Panel } from '@/components/zen/panel';
import { timeAgo } from '@/features/channels/status';
import { DeliveryRow } from '@/features/webhooks/delivery-row';
import {
    endpointState,
    eventSummary,
    toneDot,
    toneText,
} from '@/features/webhooks/status';
import type {
    WebhookChannelOption,
    WebhookDelivery,
    WebhookEndpoint,
} from '@/features/webhooks/types';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';

export type EndpointAction =
    | 'test'
    | 'edit'
    | 'pause'
    | 'enable'
    | 'rotate'
    | 'delete';

type Props = {
    endpoint: WebhookEndpoint;
    /** The workspace's channels, to name the ones an endpoint is limited to. */
    channels: WebhookChannelOption[];
    canManage: boolean;
    now: number;
    /** The action that is running for this endpoint, if any. */
    busy: string | null;
    onAction: (action: EndpointAction, endpoint: WebhookEndpoint) => void;
    onResend: (endpoint: WebhookEndpoint, delivery: WebhookDelivery) => void;
};

/** One endpoint: where it points, how it is doing, what it gets, and its recent deliveries. */
export function EndpointCard({
    endpoint,
    channels,
    canManage,
    now,
    busy,
    onAction,
    onResend,
}: Props) {
    const [showLog, setShowLog] = useState(endpoint.deliveries.length > 0);
    const state = endpointState(endpoint);
    const enabled = endpoint.status === 'enabled';
    const all = endpoint.events.includes('*');

    return (
        <Panel
            layout="position"
            data-test="webhook-endpoint"
            data-status={endpoint.status}
            className={cn(
                'flex flex-col gap-5 rounded-[22px] p-5 sm:p-7',
                endpoint.status === 'disabled' && 'border-bad/40',
            )}
        >
            <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
                <div className="min-w-0 flex-1 basis-64">
                    <span
                        data-test="webhook-status"
                        className={cn(
                            'inline-flex h-8 items-center gap-2 rounded-full border border-white/10 bg-panel-2 px-3 text-sm font-semibold',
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
                    {!endpoint.livemode && (
                        <span
                            data-test="webhook-test-mode"
                            title="Only gets events of posts made with a test API key"
                            className="ml-2 inline-flex h-8 items-center rounded-full border border-warn/40 bg-warn/10 px-3 text-sm font-semibold text-warn"
                        >
                            Test mode
                        </span>
                    )}
                    {endpoint.channel_ids !== null && (
                        <span
                            data-test="webhook-channels"
                            title={channels
                                .filter((channel) =>
                                    endpoint.channel_ids?.includes(channel.id),
                                )
                                .map((channel) => channel.name)
                                .join(', ')}
                            className="ml-2 inline-flex h-8 items-center rounded-full border border-white/10 bg-panel-2 px-3 text-sm font-semibold text-muted-foreground"
                        >
                            {endpoint.channel_ids.length === 1
                                ? '1 channel'
                                : `${endpoint.channel_ids.length} channels`}
                        </span>
                    )}
                    <h2 className="mt-3 font-mono text-lg leading-snug font-semibold break-all sm:text-xl">
                        {endpoint.url}
                    </h2>
                    {endpoint.description && (
                        <p className="mt-1 text-[15px] text-muted-foreground">
                            {endpoint.description}
                        </p>
                    )}
                </div>

                {canManage && (
                    <div className="flex items-center gap-2">
                        <Button
                            variant="secondary"
                            data-test="webhook-test"
                            disabled={busy !== null}
                            onClick={() => onAction('test', endpoint)}
                        >
                            <Send />
                            {busy === 'test' ? 'Sending…' : 'Send test event'}
                        </Button>
                        {/* Not modal: its items open dialogs, and two modal layers fight over the page. */}
                        <DropdownMenu modal={false}>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    variant="outline"
                                    size="icon"
                                    data-test="webhook-menu"
                                    aria-label={`More actions for ${endpoint.url}`}
                                >
                                    <MoreHorizontal />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align="end"
                                className="w-60 rounded-[20px] border-white/10 p-2"
                            >
                                <MenuItem
                                    test="webhook-edit"
                                    onSelect={() => onAction('edit', endpoint)}
                                >
                                    <Pencil /> Edit
                                </MenuItem>
                                <MenuItem
                                    test={
                                        enabled
                                            ? 'webhook-pause'
                                            : 'webhook-enable'
                                    }
                                    onSelect={() =>
                                        onAction(
                                            enabled ? 'pause' : 'enable',
                                            endpoint,
                                        )
                                    }
                                >
                                    {enabled ? <Pause /> : <Play />}
                                    {enabled ? 'Pause' : 'Enable'}
                                </MenuItem>
                                <MenuItem
                                    test="webhook-rotate"
                                    onSelect={() =>
                                        onAction('rotate', endpoint)
                                    }
                                >
                                    <KeyRound /> New signing secret
                                </MenuItem>
                                <DropdownMenuSeparator className="bg-white/10" />
                                <MenuItem
                                    test="webhook-delete"
                                    className="text-bad focus:text-bad"
                                    onSelect={() =>
                                        onAction('delete', endpoint)
                                    }
                                >
                                    <Trash2 /> Delete
                                </MenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                )}
            </div>

            {state.detail && (
                <p
                    role={state.tone === 'bad' ? 'alert' : undefined}
                    className={cn(
                        'rounded-2xl border px-4 py-3 text-[15px] font-medium',
                        state.tone === 'bad' &&
                            'border-bad/30 bg-bad/10 text-bad',
                        state.tone === 'warn' &&
                            'border-warn/30 bg-warn/10 text-warn',
                        state.tone === 'muted' &&
                            'border-white/10 bg-panel-2 text-muted-foreground',
                    )}
                >
                    {state.detail}
                    {!enabled && canManage && ' Enable it from the menu.'}
                </p>
            )}

            <div className="flex flex-wrap gap-1.5">
                {all ? (
                    <EventChip>All events</EventChip>
                ) : (
                    endpoint.events.map((event) => (
                        <EventChip key={event}>{event}</EventChip>
                    ))
                )}
            </div>

            <p className="text-sm text-muted-foreground">
                {endpoint.last_success_at
                    ? `Last delivered ${timeAgo(endpoint.last_success_at, now)}`
                    : 'Nothing delivered yet'}
                {' · '}
                Added {timeAgo(endpoint.created_at, now)}
                {endpoint.previous_secret_expires_at &&
                    ` · The old secret stops working ${timeAgo(endpoint.previous_secret_expires_at, now)}`}
            </p>

            <div className="grid gap-3 border-t border-white/10 pt-4">
                <button
                    type="button"
                    aria-expanded={showLog}
                    data-test="webhook-log-toggle"
                    onClick={() => setShowLog(!showLog)}
                    className="flex items-center justify-between gap-3 rounded-xl text-left outline-none focus-visible:ring-2 focus-visible:ring-foreground"
                >
                    <span className="text-[15px] font-semibold">
                        Recent deliveries
                        <span className="ml-2 font-normal text-muted-foreground">
                            {endpoint.deliveries.length === 0
                                ? 'None yet'
                                : `${eventSummary(endpoint.events)} · last ${endpoint.deliveries.length}`}
                        </span>
                    </span>
                    <ChevronDown
                        aria-hidden
                        className={cn(
                            'size-4 shrink-0 text-muted-foreground transition-transform',
                            showLog && 'rotate-180',
                        )}
                    />
                </button>

                <AnimatePresence initial={false}>
                    {showLog && (
                        <motion.div
                            initial={{ height: 0, opacity: 0 }}
                            animate={{ height: 'auto', opacity: 1 }}
                            exit={{ height: 0, opacity: 0 }}
                            transition={ease}
                            className="overflow-hidden"
                        >
                            {endpoint.deliveries.length === 0 ? (
                                <p className="text-[15px] text-muted-foreground">
                                    Every event sent to this address shows up
                                    here with what your server answered.
                                    {canManage &&
                                        ' Send a test event to see the first one.'}
                                </p>
                            ) : (
                                <ul className="grid gap-2">
                                    {endpoint.deliveries.map((delivery) => (
                                        <DeliveryRow
                                            key={delivery.id}
                                            delivery={delivery}
                                            now={now}
                                            canResend={canManage && enabled}
                                            busy={busy !== null}
                                            onResend={(item) =>
                                                onResend(endpoint, item)
                                            }
                                        />
                                    ))}
                                </ul>
                            )}
                        </motion.div>
                    )}
                </AnimatePresence>
            </div>
        </Panel>
    );
}

function EventChip({ children }: { children: React.ReactNode }) {
    return (
        <span className="rounded-full border border-white/10 bg-panel-2 px-3 py-1 font-mono text-[13px] font-medium">
            {children}
        </span>
    );
}

function MenuItem({
    test,
    className,
    onSelect,
    children,
}: {
    test: string;
    className?: string;
    onSelect: () => void;
    children: React.ReactNode;
}) {
    return (
        <DropdownMenuItem
            data-test={test}
            className={cn(
                'cursor-pointer gap-2.5 rounded-xl px-3 py-2.5 text-[15px] font-semibold',
                className,
            )}
            onSelect={onSelect}
        >
            {children}
        </DropdownMenuItem>
    );
}
