import { Head, router } from '@inertiajs/react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useState } from 'react';
import { BillingDetails } from '@/features/billing/billing-details';
import { CancelDialog } from '@/features/billing/cancel-dialog';
import { ConfirmPlanDialog } from '@/features/billing/confirm-plan-dialog';
import type { PlanChoice } from '@/features/billing/confirm-plan-dialog';
import { CouponForm } from '@/features/billing/coupon-form';
import { CurrentPlan } from '@/features/billing/current-plan';
import { InvoiceList } from '@/features/billing/invoice-list';
import { OverPlanNotice } from '@/features/billing/over-plan-notice';
import { PaymentMethod } from '@/features/billing/payment-method';
import { PlanPicker } from '@/features/billing/plan-picker';
import { StatusBanner } from '@/features/billing/status-banner';
import type { BillingPageProps } from '@/features/billing/types';
import { UsageMeters } from '@/features/billing/usage-meters';
import SettingsLayout from '@/layouts/settings/layout';
import { fadeUp } from '@/lib/motion';

/** How often the page asks again while a payment is being confirmed. */
const POLL_MS = 3000;

export default function Billing({
    workspace,
    canManage,
    subscription,
    usage,
    overPlan,
    plans,
    currencies,
    currency,
    gateways,
    paymentMethod,
    details,
    invoices,
    tax,
    checkout,
}: BillingPageProps) {
    const [choice, setChoice] = useState<PlanChoice | null>(null);
    const [cancelling, setCancelling] = useState(false);

    const confirming = checkout?.status === 'pending';

    // The gateway confirms a payment by webhook, a moment after the owner is
    // back: keep asking until the server says how it ended.
    useEffect(() => {
        if (!confirming) {
            return;
        }

        const timer = window.setInterval(() => router.reload(), POLL_MS);

        return () => window.clearInterval(timer);
    }, [confirming]);

    const toPlans = () =>
        document
            .getElementById('plans')
            ?.scrollIntoView({ behavior: 'smooth', block: 'start' });

    const payable = currencies.filter(
        (candidate) => (gateways[candidate] ?? []).length > 0,
    );

    return (
        <SettingsLayout
            lead="Plan &"
            accent="billing"
            description={`The plan of ${workspace.name}, what it uses, and how it is paid for.`}
        >
            <Head title="Plan and billing" />

            <AnimatePresence initial={false}>
                <StatusBanner
                    key={confirming ? 'confirming' : subscription.state}
                    workspace={workspace.slug}
                    canManage={canManage}
                    subscription={subscription}
                    checkout={checkout}
                    onChoosePlan={toPlans}
                />
            </AnimatePresence>

            {checkout && checkout.status !== 'pending' && (
                <motion.p
                    variants={fadeUp}
                    role="status"
                    data-test="billing-checkout-result"
                    data-status={checkout.status}
                    className="rounded-[22px] border border-white/10 bg-panel/85 p-5 text-[15px] text-pretty backdrop-blur-xl"
                >
                    {checkout.status === 'completed'
                        ? 'Payment confirmed. Thank you!'
                        : 'That payment did not go through, and nothing was changed. You can try again below.'}
                </motion.p>
            )}

            {!canManage && (
                <motion.p
                    variants={fadeUp}
                    role="status"
                    data-test="billing-read-only"
                    className="rounded-[22px] border border-white/10 bg-panel/85 p-5 text-[15px] text-pretty text-muted-foreground backdrop-blur-xl"
                >
                    Only the owner of this workspace can change the plan or how
                    it is paid for. You can look.
                </motion.p>
            )}

            <CurrentPlan
                workspace={workspace.slug}
                canManage={canManage}
                subscription={subscription}
                onChoosePlan={toPlans}
                onCancel={() => setCancelling(true)}
            />

            <OverPlanNotice workspace={workspace.slug} overPlan={overPlan} />

            <UsageMeters usage={usage} />

            <PlanPicker
                canManage={canManage}
                subscription={subscription}
                plans={plans}
                currencies={currencies}
                currency={currency}
                payable={payable}
                onChoose={(plan, price) => setChoice({ plan, price })}
                onCancel={() => setCancelling(true)}
            />

            <PaymentMethod
                workspace={workspace.slug}
                canManage={canManage}
                subscription={subscription}
                paymentMethod={paymentMethod}
            />

            <CouponForm
                workspace={workspace.slug}
                canManage={canManage}
                subscription={subscription}
            />

            <BillingDetails
                workspace={workspace.slug}
                canManage={canManage}
                details={details}
                taxLabel={tax.label}
            />

            <InvoiceList invoices={invoices} taxLabel={tax.label} />

            <ConfirmPlanDialog
                workspace={workspace.slug}
                choice={choice}
                taxLabel={tax.label}
                onClose={() => setChoice(null)}
            />

            <CancelDialog
                open={cancelling}
                workspace={workspace.slug}
                subscription={subscription}
                onClose={() => setCancelling(false)}
            />
        </SettingsLayout>
    );
}
