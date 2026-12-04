import { router } from '@inertiajs/react';
import { CircleAlert, Clock } from 'lucide-react';
import { motion } from 'motion/react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { day, inDays, money } from '@/features/billing/format';
import type {
    BillingCheckout,
    BillingSubscription,
} from '@/features/billing/types';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { pay, resume } from '@/routes/billing';

type Props = {
    workspace: string;
    canManage: boolean;
    subscription: BillingSubscription;
    checkout: BillingCheckout | null;
    onChoosePlan: () => void;
};

type Tone = 'bad' | 'warn' | 'info';

const tones: Record<Tone, string> = {
    bad: 'border-bad/40 bg-bad/10',
    warn: 'border-warn/40 bg-warn/10',
    info: 'border-white/15 bg-panel/85',
};

const titles: Record<Tone, string> = {
    bad: 'text-bad',
    warn: 'text-warn',
    info: 'text-foreground',
};

/**
 * The one thing that needs attention, if anything does: a payment being
 * confirmed, a payment that failed, a trial about to end, a plan that is
 * cancelled. Shown above everything else on the billing screen.
 */
export function StatusBanner({
    workspace,
    canManage,
    subscription,
    checkout,
    onChoosePlan,
}: Props) {
    const [busy, setBusy] = useState(false);

    const post = (url: string) =>
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
            },
        );

    if (checkout?.status === 'pending') {
        return (
            <Banner
                tone="info"
                test="billing-confirming"
                icon={<Spinner />}
                title="Confirming your payment"
            >
                This takes a few seconds. You can stay here: the page updates by
                itself when the payment provider confirms.
            </Banner>
        );
    }

    if (subscription.state === 'past_due') {
        const invoice = subscription.open_invoice;

        return (
            <Banner
                tone="bad"
                test="billing-past-due"
                icon={<CircleAlert />}
                title={
                    invoice
                        ? `We could not take ${money(invoice.total_minor, invoice.currency)} for your plan`
                        : 'The last payment for your plan failed'
                }
                action={
                    canManage && (
                        <Button
                            data-test="billing-pay-now"
                            disabled={busy}
                            onClick={() => post(pay(workspace).url)}
                        >
                            Pay now
                        </Button>
                    )
                }
            >
                {subscription.next_retry_at
                    ? `We try again on ${day(subscription.next_retry_at)}. `
                    : ''}
                {subscription.grace_ends_at
                    ? `Nothing changes until ${day(subscription.grace_ends_at)}. After that this workspace moves to the free plan; nothing is deleted.`
                    : 'Pay now or change your payment method to keep your plan.'}
            </Banner>
        );
    }

    if (subscription.state === 'trialing') {
        return (
            <Banner
                tone="warn"
                test="billing-trial"
                icon={<Clock />}
                title={`Your ${subscription.plan?.name ?? ''} trial ends ${inDays(subscription.trial_ends_at)}`}
                action={
                    canManage && (
                        <Button
                            data-test="billing-trial-subscribe"
                            onClick={onChoosePlan}
                        >
                            Subscribe
                        </Button>
                    )
                }
            >
                On {day(subscription.trial_ends_at)} this workspace moves to the
                free plan unless you subscribe. Nothing is deleted either way.
            </Banner>
        );
    }

    if (subscription.state === 'canceling') {
        return (
            <Banner
                tone="warn"
                test="billing-canceling"
                icon={<Clock />}
                title={`Your plan ends on ${day(subscription.current_period_end)}`}
                action={
                    canManage && (
                        <Button
                            data-test="billing-resume"
                            disabled={busy}
                            onClick={() => post(resume(workspace).url)}
                        >
                            Resume plan
                        </Button>
                    )
                }
            >
                You cancelled {subscription.plan?.name}. It stays as it is until
                then, and this workspace moves to the free plan after.
            </Banner>
        );
    }

    return null;
}

function Banner({
    tone,
    test,
    icon,
    title,
    action,
    children,
}: {
    tone: Tone;
    test: string;
    icon: ReactNode;
    title: string;
    action?: ReactNode;
    children: ReactNode;
}) {
    return (
        <motion.div
            layout
            role="status"
            data-test={test}
            initial={{ opacity: 0, y: -8 }}
            animate={{ opacity: 1, y: 0 }}
            exit={{ opacity: 0, y: -8 }}
            transition={ease}
            className={cn(
                'flex flex-col gap-4 rounded-[22px] border p-5 backdrop-blur-xl sm:flex-row sm:items-center sm:p-6',
                tones[tone],
            )}
        >
            <span
                aria-hidden
                className={cn('shrink-0 [&_svg]:size-6', titles[tone])}
            >
                {icon}
            </span>
            <div className="min-w-0 flex-1">
                <p
                    className={cn(
                        'text-[17px] leading-snug font-semibold text-pretty',
                        titles[tone],
                    )}
                >
                    {title}
                </p>
                <p className="mt-1 text-[15px] text-pretty text-muted-foreground">
                    {children}
                </p>
            </div>
            {action && <div className="shrink-0">{action}</div>}
        </motion.div>
    );
}
