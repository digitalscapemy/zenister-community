import { useForm } from '@inertiajs/react';
import { Ticket } from 'lucide-react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import {
    SettingsRow,
    SettingsSection,
} from '@/components/zen/settings-section';
import { FieldError, ZenInput } from '@/components/zen/form';
import { day } from '@/features/billing/format';
import type { BillingSubscription } from '@/features/billing/types';
import { coupon as couponRoute } from '@/routes/billing';

type Props = {
    workspace: string;
    canManage: boolean;
    subscription: BillingSubscription;
};

/** The coupon on a running plan, or the field to add one. */
export function CouponForm({ workspace, canManage, subscription }: Props) {
    const form = useForm({ code: '' });
    const active = subscription.coupon;

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.post(couponRoute(workspace).url, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    // Before there is a paid plan, the coupon is entered at checkout.
    if (!active && !(canManage && subscription.is_paid)) {
        return null;
    }

    const error =
        form.errors.code ?? (form.errors as Record<string, string>).coupon;

    return (
        <SettingsSection
            title="Coupon"
            description={
                active
                    ? 'This discount is taken off your invoices.'
                    : 'A code you add here is taken off your next invoice.'
            }
        >
            {active ? (
                <SettingsRow data-test="billing-coupon-active">
                    <div className="flex min-w-0 items-center gap-3">
                        <span className="grid size-11 shrink-0 place-items-center rounded-2xl border border-white/10 bg-background">
                            <Ticket className="size-5" />
                        </span>
                        <div className="min-w-0">
                            <p className="font-mono text-[15px] font-semibold">
                                {active.code}
                            </p>
                            <p className="text-sm text-muted-foreground">
                                {active.summary}
                                {active.ends_at
                                    ? `, until ${day(active.ends_at)}`
                                    : ''}
                            </p>
                        </div>
                    </div>
                </SettingsRow>
            ) : (
                <form onSubmit={submit} className="grid gap-2">
                    <div className="flex gap-2">
                        <ZenInput
                            name="code"
                            data-test="billing-coupon-code"
                            aria-label="Coupon code"
                            value={form.data.code}
                            onChange={(event) =>
                                form.setData(
                                    'code',
                                    event.target.value.toUpperCase(),
                                )
                            }
                            placeholder="Coupon code"
                            autoComplete="off"
                            maxLength={64}
                            aria-invalid={Boolean(error)}
                            required
                        />
                        <Button
                            type="submit"
                            variant="secondary"
                            className="h-12 shrink-0"
                            data-test="billing-coupon-submit"
                            disabled={form.processing}
                        >
                            Apply coupon
                        </Button>
                    </div>
                    <FieldError message={error} />
                </form>
            )}
        </SettingsSection>
    );
}
