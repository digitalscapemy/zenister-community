import { router } from '@inertiajs/react';
import { motion } from 'motion/react';
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { FieldError, ZenInput } from '@/components/zen/form';
import { day, money, perInterval, price } from '@/features/billing/format';
import type {
    BillingPlan,
    BillingPreview,
    BillingPrice,
} from '@/features/billing/types';
import { errorMessage, isAbort, request } from '@/features/posts/api';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { preview as previewRoute, subscribe } from '@/routes/billing';

export type PlanChoice = { plan: BillingPlan; price: BillingPrice };

type Props = {
    /** The slug of the workspace. */
    workspace: string;
    /** The plan and price that were picked; `null` keeps the dialog closed. */
    choice: PlanChoice | null;
    taxLabel: string;
    onClose: () => void;
};

/**
 * The step between picking a plan and it happening: what it costs today,
 * how to pay, and when it starts. The sums come from the server.
 */
export function ConfirmPlanDialog({
    workspace,
    choice,
    taxLabel,
    onClose,
}: Props) {
    return (
        <Dialog
            open={choice !== null}
            onOpenChange={(next) => !next && onClose()}
        >
            <DialogContent className="sm:max-w-xl">
                {choice && (
                    <ConfirmPlan
                        key={choice.price.id}
                        workspace={workspace}
                        choice={choice}
                        taxLabel={taxLabel}
                        onClose={onClose}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

function ConfirmPlan({
    workspace,
    choice,
    taxLabel,
    onClose,
}: Omit<Props, 'choice'> & { choice: PlanChoice }) {
    const [preview, setPreview] = useState<BillingPreview | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [gateway, setGateway] = useState<string | null>(null);
    const [code, setCode] = useState('');
    const [applied, setApplied] = useState('');
    const [processing, setProcessing] = useState(false);

    // Ask the server for the sums: on open, and again when the way to pay or the coupon changes.
    useEffect(() => {
        const controller = new AbortController();

        request<BillingPreview>(
            previewRoute(workspace),
            {
                price_id: choice.price.id,
                gateway,
                coupon: applied || null,
            },
            controller.signal,
        )
            .then((data) => {
                setPreview(data);
                setError(null);
            })
            .catch((caught: unknown) => {
                if (!isAbort(caught)) {
                    setError(errorMessage(caught));
                }
            });

        return () => controller.abort();
    }, [workspace, choice.price.id, gateway, applied]);

    const submit = (trial: boolean) => {
        router.post(
            subscribe(workspace).url,
            {
                price_id: choice.price.id,
                gateway: preview?.gateway ?? gateway,
                coupon: applied || null,
                trial,
            },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: onClose,
                onError: (errors) =>
                    setError(
                        errors.billing ??
                            errors.coupon ??
                            errors.gateway ??
                            Object.values(errors)[0] ??
                            'Something went wrong. Try again.',
                    ),
            },
        );
    };

    const applyCoupon = (event: FormEvent) => {
        event.preventDefault();
        setApplied(code.trim());
    };

    const quote = preview?.quote ?? null;
    const isDowngrade = preview?.mode === 'downgrade';
    const isCheckout = preview?.mode === 'checkout';
    const total = quote ? money(quote.total_minor, quote.currency) : '';

    const title = !preview
        ? choice.plan.name
        : isDowngrade
          ? `Move to ${preview.plan}`
          : preview.mode === 'upgrade'
            ? `Upgrade to ${preview.plan}`
            : `Subscribe to ${preview.plan}`;

    return (
        <div className="grid gap-6">
            <DialogHeader>
                <DialogTitle data-test="billing-confirm-title">
                    {title}
                </DialogTitle>
                <DialogDescription>
                    {price(choice.price.amount_minor, choice.price.currency)}{' '}
                    {perInterval(choice.price.interval)}
                    {choice.price.tax_inclusive ? `, ${taxLabel} included` : ''}
                    .
                </DialogDescription>
            </DialogHeader>

            {!preview && !error && (
                <div
                    role="status"
                    className="flex items-center gap-3 text-muted-foreground"
                >
                    <Spinner /> Working out the total
                </div>
            )}

            {preview && isCheckout && preview.gateways.length > 1 && (
                <div className="grid gap-2">
                    <p
                        id="billing-gateway-label"
                        className="text-[15px] font-medium"
                    >
                        How do you want to pay?
                    </p>
                    <div
                        role="radiogroup"
                        aria-labelledby="billing-gateway-label"
                        className="grid gap-2 sm:grid-cols-2"
                    >
                        {preview.gateways.map((option) => {
                            const selected = preview.gateway === option.key;

                            return (
                                <button
                                    key={option.key}
                                    type="button"
                                    role="radio"
                                    aria-checked={selected}
                                    data-test="billing-gateway"
                                    data-gateway={option.key}
                                    onClick={() => setGateway(option.key)}
                                    className={cn(
                                        'flex flex-col gap-1 rounded-2xl border bg-panel-2 px-4 py-3 text-left transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                        selected
                                            ? 'border-primary'
                                            : 'border-white/10 hover:border-white/25',
                                    )}
                                >
                                    <span className="text-[15px] font-semibold">
                                        {option.label}
                                    </span>
                                    <span className="text-sm text-pretty text-muted-foreground">
                                        {option.description}
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                </div>
            )}

            {preview && isCheckout && (
                <form onSubmit={applyCoupon} className="grid gap-2">
                    <label
                        htmlFor="billing-coupon"
                        className="text-[15px] font-medium"
                    >
                        Coupon
                    </label>
                    <div className="flex gap-2">
                        <ZenInput
                            id="billing-coupon"
                            data-test="billing-coupon-input"
                            value={code}
                            onChange={(event) =>
                                setCode(event.target.value.toUpperCase())
                            }
                            placeholder="Have a code?"
                            autoComplete="off"
                            maxLength={64}
                            aria-invalid={Boolean(preview.coupon_error)}
                        />
                        <Button
                            type="submit"
                            variant="secondary"
                            className="h-12 shrink-0"
                            data-test="billing-coupon-apply"
                            disabled={code.trim() === applied}
                        >
                            Apply
                        </Button>
                    </div>
                    <FieldError message={preview.coupon_error ?? undefined} />
                    {quote?.coupon && (
                        <p
                            data-test="billing-coupon-applied"
                            className="text-sm font-medium text-ok"
                        >
                            {quote.coupon.code}: {quote.coupon.summary}.
                        </p>
                    )}
                </form>
            )}

            {quote && (
                <motion.dl
                    initial={{ opacity: 0 }}
                    animate={{ opacity: 1 }}
                    transition={ease}
                    data-test="billing-quote"
                    className="grid gap-2 rounded-2xl border border-white/10 bg-panel-2 p-4 text-[15px]"
                >
                    {quote.lines.map((line) => (
                        <Row
                            key={line.description}
                            label={line.description}
                            value={money(line.amount_minor, quote.currency)}
                        />
                    ))}
                    {quote.discount_minor > 0 && (
                        <Row
                            label="Discount"
                            value={money(-quote.discount_minor, quote.currency)}
                        />
                    )}
                    {quote.tax_minor > 0 && (
                        <Row
                            label={`${taxLabel} ${quote.tax_rate}%${quote.tax_inclusive ? ' (included)' : ''}`}
                            value={money(quote.tax_minor, quote.currency)}
                        />
                    )}
                    <div className="mt-1 flex items-baseline justify-between gap-4 border-t border-white/10 pt-3">
                        <dt className="font-semibold">
                            {preview?.estimate ? 'About, today' : 'Today'}
                        </dt>
                        <dd
                            data-test="billing-quote-total"
                            className="font-display text-2xl font-extrabold tracking-[-0.02em]"
                        >
                            {total}
                        </dd>
                    </div>
                </motion.dl>
            )}

            {preview && (
                <p className="text-[15px] text-pretty text-muted-foreground">
                    {isDowngrade
                        ? `Nothing is charged now. You keep ${preview.from_plan} until ${day(preview.effective_at)}, then ${preview.plan} starts. Whatever goes beyond its limits is paused, never deleted.`
                        : preview.mode === 'upgrade'
                          ? preview.estimate
                              ? `${preview.plan} starts at once. You pay the difference for the rest of this period; the payment provider works out the exact amount.`
                              : `${preview.plan} starts at once. You pay only the difference for the rest of this period.`
                          : preview.trial_days
                            ? `You can also try ${preview.plan} free for ${preview.trial_days} days first, without a payment method.`
                            : `Renews ${choice.price.interval === 'year' ? 'every year' : 'every month'} until you cancel. You can cancel any time.`}
                </p>
            )}

            {error && (
                <p
                    role="alert"
                    data-test="billing-confirm-error"
                    className="rounded-2xl border border-bad/30 bg-bad/10 px-4 py-3 text-[15px] font-medium text-bad"
                >
                    {error}
                </p>
            )}

            <DialogFooter>
                <DialogClose asChild>
                    <Button type="button" variant="secondary">
                        Not now
                    </Button>
                </DialogClose>
                {preview && isCheckout && preview.trial_days && (
                    <Button
                        variant="secondary"
                        data-test="billing-start-trial"
                        disabled={processing}
                        onClick={() => submit(true)}
                    >
                        Try free for {preview.trial_days} days
                    </Button>
                )}
                <Button
                    data-test="billing-confirm"
                    disabled={
                        processing ||
                        !preview ||
                        (isCheckout && !preview.gateway)
                    }
                    onClick={() => submit(false)}
                >
                    {!preview
                        ? 'Continue'
                        : isDowngrade
                          ? `Move to ${preview.plan}`
                          : preview.redirects
                            ? 'Continue to payment'
                            : `Pay ${total} and upgrade`}
                </Button>
            </DialogFooter>
        </div>
    );
}

function Row({ label, value }: { label: string; value: string }) {
    return (
        <div className="flex items-baseline justify-between gap-4">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="font-mono">{value}</dd>
        </div>
    );
}
