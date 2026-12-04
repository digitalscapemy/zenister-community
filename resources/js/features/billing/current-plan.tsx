import { router } from '@inertiajs/react';
import { ExternalLink } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Panel } from '@/components/zen/panel';
import { day, inDays, perInterval, price } from '@/features/billing/format';
import type {
    BillingState,
    BillingSubscription,
} from '@/features/billing/types';
import { fadeUpStagger } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { keep, portal } from '@/routes/billing';

type Props = {
    workspace: string;
    canManage: boolean;
    subscription: BillingSubscription;
    onChoosePlan: () => void;
    onCancel: () => void;
};

const states: Record<BillingState, { label: string; className: string }> = {
    free: { label: 'Free', className: 'text-muted-foreground' },
    trialing: { label: 'Trial', className: 'text-warn' },
    active: { label: 'Active', className: 'text-ok' },
    past_due: { label: 'Payment failed', className: 'text-bad' },
    canceling: { label: 'Cancelled', className: 'text-warn' },
    comped: { label: 'Complimentary', className: 'text-ok' },
};

/** The plan the workspace is on: name, price, what happens next. */
export function CurrentPlan({
    workspace,
    canManage,
    subscription,
    onChoosePlan,
    onCancel,
}: Props) {
    const [busy, setBusy] = useState(false);
    const state = states[subscription.state];

    const send = (
        route: { url: string; method: string },
        method: 'post' | 'delete',
    ) =>
        router.visit(route.url, {
            method,
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });

    const canCancel =
        canManage &&
        (subscription.state === 'active' ||
            subscription.state === 'past_due' ||
            subscription.state === 'trialing');

    return (
        <Panel
            variants={fadeUpStagger}
            data-test="billing-current-plan"
            className="relative overflow-hidden rounded-[22px] p-6 sm:p-8"
        >
            {/* The brand gradient, as a soft edge of light behind the plan name. */}
            <div
                aria-hidden
                className="pointer-events-none absolute -top-24 -right-16 size-72 rounded-full opacity-35 blur-3xl"
                style={{
                    background:
                        'linear-gradient(135deg, #ffb347, #ff7a45 35%, #ff4d9d 70%, #a07dff)',
                }}
            />

            <div className="relative flex flex-wrap items-end justify-between gap-x-8 gap-y-6">
                <div className="min-w-0">
                    <p className="flex items-center gap-2 text-sm font-semibold">
                        <span
                            aria-hidden
                            className={cn(
                                'size-2 rounded-full bg-current',
                                state.className,
                            )}
                        />
                        <span
                            data-test="billing-state"
                            className={state.className}
                        >
                            {state.label}
                        </span>
                    </p>
                    <h2
                        data-test="billing-plan-name"
                        className="mt-2 font-display text-[clamp(2.4rem,6vw,3.6rem)] leading-none font-extrabold tracking-[-0.035em]"
                    >
                        {subscription.plan?.name ?? 'No plan'}
                    </h2>
                    <p className="mt-3 max-w-[52ch] text-base text-pretty text-muted-foreground sm:text-lg">
                        {nextLine(subscription)}
                    </p>
                </div>

                {subscription.amount_minor !== null &&
                    subscription.currency &&
                    subscription.interval && (
                        <p className="shrink-0 text-right">
                            <span className="font-display text-4xl font-extrabold tracking-[-0.03em]">
                                {price(
                                    subscription.amount_minor,
                                    subscription.currency,
                                )}
                            </span>
                            <span className="block text-sm text-muted-foreground">
                                {perInterval(subscription.interval)}
                                {subscription.gateway_label
                                    ? `, paid by ${subscription.gateway_label.toLowerCase()}`
                                    : ''}
                            </span>
                        </p>
                    )}
            </div>

            {subscription.pending && (
                <div
                    data-test="billing-pending-change"
                    className="relative mt-6 flex flex-col gap-3 rounded-2xl border border-white/10 bg-panel-2 p-4 sm:flex-row sm:items-center sm:justify-between"
                >
                    <p className="text-[15px] text-pretty">
                        Moves to{' '}
                        <strong>
                            {subscription.pending.plan} (
                            {price(
                                subscription.pending.amount_minor,
                                subscription.pending.currency,
                            )}{' '}
                            {perInterval(subscription.pending.interval)})
                        </strong>{' '}
                        on {day(subscription.current_period_end)}.
                    </p>
                    {canManage && (
                        <Button
                            variant="secondary"
                            size="sm"
                            data-test="billing-keep-plan"
                            disabled={busy}
                            onClick={() => send(keep(workspace), 'delete')}
                        >
                            Keep {subscription.plan?.name}
                        </Button>
                    )}
                </div>
            )}

            {canManage && (
                <div className="relative mt-7 flex flex-wrap gap-3">
                    <Button
                        size="lg"
                        data-test="billing-change-plan"
                        onClick={onChoosePlan}
                    >
                        {subscription.is_paid ? 'Change plan' : 'See plans'}
                    </Button>
                    {subscription.has_portal && (
                        <Button
                            size="lg"
                            variant="secondary"
                            data-test="billing-portal"
                            disabled={busy}
                            onClick={() => send(portal(workspace), 'post')}
                        >
                            <ExternalLink /> Manage in Stripe
                        </Button>
                    )}
                    {canCancel && (
                        <Button
                            size="lg"
                            variant="ghost"
                            data-test="billing-cancel"
                            className="text-muted-foreground"
                            onClick={onCancel}
                        >
                            {subscription.state === 'trialing'
                                ? 'End trial'
                                : 'Cancel plan'}
                        </Button>
                    )}
                </div>
            )}
        </Panel>
    );
}

/** One sentence: what the plan costs next, or when it ends. */
function nextLine(subscription: BillingSubscription): string {
    switch (subscription.state) {
        case 'trialing':
            return `Free trial, ends ${inDays(subscription.trial_ends_at)} on ${day(subscription.trial_ends_at)}. No payment method needed until then.`;
        case 'past_due':
            return 'The last payment failed. Your plan is kept for now while we try again.';
        case 'canceling':
            return `Ends on ${day(subscription.current_period_end)}. Nothing more is charged.`;
        case 'comped':
            return subscription.current_period_end
                ? `Given to this workspace until ${day(subscription.current_period_end)}, at no charge.`
                : 'Given to this workspace at no charge.';
        case 'active':
            return subscription.coupon
                ? `Renews on ${day(subscription.current_period_end)}, with ${subscription.coupon.code}: ${subscription.coupon.summary}.`
                : `Renews on ${day(subscription.current_period_end)}.`;
        default:
            return 'The free plan. Pick a plan below when you need more channels, posts or people.';
    }
}
