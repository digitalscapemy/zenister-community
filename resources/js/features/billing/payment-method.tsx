import { router } from '@inertiajs/react';
import { CreditCard, Landmark, Wallet } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    SettingsRow,
    SettingsSection,
} from '@/components/zen/settings-section';
import { methodLabel } from '@/features/billing/format';
import type {
    BillingPaymentMethod,
    BillingSubscription,
} from '@/features/billing/types';
import { paymentMethod as updateRoute } from '@/routes/billing';

type Props = {
    workspace: string;
    canManage: boolean;
    subscription: BillingSubscription;
    paymentMethod: BillingPaymentMethod | null;
};

/** The payment method renewals are charged to, and the way to change it. */
export function PaymentMethod({
    workspace,
    canManage,
    subscription,
    paymentMethod,
}: Props) {
    const [busy, setBusy] = useState(false);

    // FPX and e-wallets are paid by hand each time: nothing is saved to charge.
    const manual =
        paymentMethod !== null &&
        (paymentMethod.type === 'fpx' || paymentMethod.type === 'ewallet');
    const Icon =
        paymentMethod?.type === 'fpx'
            ? Landmark
            : paymentMethod?.type === 'ewallet'
              ? Wallet
              : CreditCard;

    const update = () =>
        router.post(
            updateRoute(workspace).url,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
            },
        );

    return (
        <SettingsSection
            title="Payment method"
            description={
                paymentMethod === null
                    ? 'Saved when you subscribe. Card numbers never reach Zenister: the payment provider keeps them.'
                    : manual
                      ? 'Your last payment was made by hand, so there is nothing we can charge for the next one. We email you a payment link when it is due, or you can save a card.'
                      : 'Renewals are charged to this card. Card numbers never reach Zenister: the payment provider keeps them.'
            }
        >
            {paymentMethod && (
                <SettingsRow data-test="billing-payment-method">
                    <div className="flex min-w-0 items-center gap-3">
                        <span className="grid size-11 shrink-0 place-items-center rounded-2xl border border-white/10 bg-background">
                            <Icon className="size-5" />
                        </span>
                        <div className="min-w-0">
                            <p className="truncate text-[15px] font-semibold">
                                {methodLabel(paymentMethod)}
                            </p>
                            <p className="text-sm text-muted-foreground">
                                {paymentMethod.expires
                                    ? `Expires ${paymentMethod.expires}`
                                    : manual
                                      ? 'Paid by hand each time'
                                      : 'Saved for renewals'}
                            </p>
                        </div>
                    </div>
                    {canManage && subscription.is_paid && (
                        <Button
                            variant="secondary"
                            size="sm"
                            className="shrink-0"
                            data-test="billing-update-method"
                            disabled={busy}
                            onClick={update}
                        >
                            {manual ? 'Save a card' : 'Change'}
                        </Button>
                    )}
                </SettingsRow>
            )}
        </SettingsSection>
    );
}
