import { Check, Minus } from 'lucide-react';
import { motion } from 'motion/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { SettingsSection } from '@/components/zen/settings-section';
import {
    amount,
    featureLabels,
    perInterval,
    planLimitLabels,
    price,
} from '@/features/billing/format';
import type {
    BillingInterval,
    BillingPlan,
    BillingPrice,
    BillingSubscription,
} from '@/features/billing/types';
import { fadeUp, lift, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type {
    EntitlementFeatureKey,
    EntitlementLimitKey,
} from '@/types/entitlements';

type Props = {
    canManage: boolean;
    subscription: BillingSubscription;
    plans: BillingPlan[];
    currencies: string[];
    /** The currency to start on. */
    currency: string;
    /** Currencies that can be paid right now (a gateway is set up). */
    payable: string[];
    onChoose: (plan: BillingPlan, price: BillingPrice) => void;
    /** "Downgrade" to the free plan is cancelling. */
    onCancel: () => void;
};

const limitOrder: EntitlementLimitKey[] = [
    'channels',
    'members',
    'posts_per_month',
    'media_storage_bytes',
    'active_flows',
    'api_calls_per_month',
];

const featureOrder: EntitlementFeatureKey[] = [
    'inbox',
    'insights',
    'api',
    'mcp',
];

/** The plans side by side, with a monthly/yearly and a currency switch. */
export function PlanPicker({
    canManage,
    subscription,
    plans,
    currencies,
    currency: initialCurrency,
    payable,
    onChoose,
    onCancel,
}: Props) {
    const [interval, setInterval] = useState<BillingInterval>(
        subscription.interval ?? 'month',
    );
    const [chosenCurrency, setCurrency] = useState(initialCurrency);

    const intervals = (['month', 'year'] as const).filter((candidate) =>
        plans.some((plan) =>
            plan.prices.some((option) => option.interval === candidate),
        ),
    );
    const paidPlans = plans.some((plan) => plan.prices.length > 0);
    // A running plan is billed in one currency until it ends.
    const lockedCurrency = subscription.is_paid ? subscription.currency : null;
    const currentTier = subscription.plan?.tier ?? 0;
    const currency = lockedCurrency ?? chosenCurrency;
    // On a trial the plan is theirs to try, not bought yet: it can still be chosen.
    const trialing = subscription.state === 'trialing';

    return (
        <SettingsSection
            title="Plans"
            description={
                paidPlans
                    ? 'Upgrades start at once and you pay only the difference. Downgrades start when the period you paid for ends.'
                    : 'There are no paid plans to choose from yet.'
            }
            action={
                <div className="flex flex-wrap gap-2">
                    {intervals.length > 1 && (
                        <Segmented
                            id="billing-interval"
                            label="Billing period"
                            value={interval}
                            options={[
                                { value: 'month', label: 'Monthly' },
                                { value: 'year', label: 'Yearly' },
                            ]}
                            onChange={(value) =>
                                setInterval(value as BillingInterval)
                            }
                        />
                    )}
                    {currencies.length > 1 && !lockedCurrency && (
                        <Segmented
                            id="billing-currency"
                            label="Currency"
                            value={currency}
                            options={currencies.map((value) => ({
                                value,
                                label: value,
                            }))}
                            onChange={setCurrency}
                        />
                    )}
                </div>
            }
        >
            <div
                id="plans"
                className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3"
            >
                {plans.map((plan) => {
                    const option =
                        plan.prices.find(
                            (candidate) =>
                                candidate.currency === currency &&
                                candidate.interval === interval,
                        ) ?? null;
                    const isCurrent =
                        plan.is_current &&
                        !trialing &&
                        (!subscription.is_paid ||
                            option === null ||
                            option.id === subscription.price_id);
                    const monthly = plan.prices.find(
                        (candidate) =>
                            candidate.currency === currency &&
                            candidate.interval === 'month',
                    );
                    const saving =
                        option && monthly && interval === 'year'
                            ? yearlySaving(
                                  monthly.amount_minor,
                                  option.amount_minor,
                              )
                            : 0;
                    // A trial asks for no payment method, so it does not need a gateway.
                    const blocked =
                        option !== null &&
                        !subscription.is_paid &&
                        !payable.includes(option.currency);
                    const bigger =
                        plan.tier > currentTier ||
                        (plan.is_current &&
                            subscription.interval === 'month' &&
                            interval === 'year');

                    let label = bigger ? 'Upgrade' : 'Downgrade';

                    if (!subscription.is_paid) {
                        label = plan.trial_days
                            ? `Try free for ${plan.trial_days} days`
                            : trialing && plan.is_current
                              ? `Subscribe to ${plan.name}`
                              : `Choose ${plan.name}`;
                    } else if (plan.is_current) {
                        label =
                            interval === 'year'
                                ? 'Switch to yearly'
                                : 'Switch to monthly';
                    }

                    return (
                        <motion.article
                            key={plan.id}
                            variants={fadeUp}
                            {...(isCurrent ? {} : lift)}
                            data-test="billing-plan"
                            data-plan={plan.key}
                            data-current={isCurrent || undefined}
                            className={cn(
                                'flex flex-col rounded-[20px] border bg-panel-2 p-5',
                                isCurrent
                                    ? 'border-primary'
                                    : 'border-white/10',
                            )}
                        >
                            <div className="flex items-center justify-between gap-2">
                                <h3 className="font-display text-[22px] leading-tight font-extrabold tracking-[-0.02em]">
                                    {plan.name}
                                </h3>
                                {plan.is_current && (
                                    <span className="rounded-full bg-primary px-2.5 py-0.5 text-xs font-bold text-primary-foreground">
                                        {trialing ? 'On trial' : 'Current'}
                                    </span>
                                )}
                            </div>

                            <div className="mt-3 min-h-[3.25rem]">
                                {option ? (
                                    <>
                                        <span
                                            data-test="billing-plan-price"
                                            className="font-display text-[34px] leading-none font-extrabold tracking-[-0.03em]"
                                        >
                                            {price(
                                                option.amount_minor,
                                                option.currency,
                                            )}
                                        </span>
                                        <span className="block text-sm text-muted-foreground">
                                            {perInterval(option.interval)}
                                            {interval === 'year' &&
                                                `, ${price(Math.round(option.amount_minor / 12), option.currency)} a month`}
                                        </span>
                                        {saving > 0 && (
                                            <span
                                                data-test="billing-plan-saving"
                                                className="mt-2 inline-block rounded-full border border-ok/40 px-2.5 py-0.5 text-xs font-bold text-ok"
                                            >
                                                Save {saving}% against monthly
                                            </span>
                                        )}
                                    </>
                                ) : plan.is_default ? (
                                    <>
                                        <span className="font-display text-[34px] leading-none font-extrabold tracking-[-0.03em]">
                                            Free
                                        </span>
                                        <span className="block text-sm text-muted-foreground">
                                            for as long as you like
                                        </span>
                                    </>
                                ) : (
                                    <span className="text-sm text-muted-foreground">
                                        Not sold{' '}
                                        {interval === 'year'
                                            ? 'yearly'
                                            : 'monthly'}{' '}
                                        in {currency}.
                                    </span>
                                )}
                            </div>

                            {plan.description && (
                                <p className="mt-3 text-sm text-pretty text-muted-foreground">
                                    {plan.description}
                                </p>
                            )}

                            <ul className="mt-4 grid gap-2 text-[15px]">
                                {limitOrder.map((key) => {
                                    const value = plan.limits[key];

                                    if (value === 0) {
                                        return null;
                                    }

                                    return (
                                        <li
                                            key={key}
                                            className="flex items-start gap-2"
                                        >
                                            <Check className="mt-1 size-4 shrink-0 text-ok" />
                                            <span>
                                                <strong>
                                                    {value === null
                                                        ? 'Unlimited'
                                                        : amount(key, value)}
                                                </strong>{' '}
                                                {planLimitLabels[key]}
                                            </span>
                                        </li>
                                    );
                                })}
                                {plan.features.insights &&
                                    historyDays(plan) !== 0 && (
                                        <li className="flex items-start gap-2">
                                            <Check className="mt-1 size-4 shrink-0 text-ok" />
                                            <span>
                                                <strong>
                                                    {historyDays(plan) === null
                                                        ? 'Unlimited'
                                                        : `${historyDays(plan)?.toLocaleString('en-US')} days of`}
                                                </strong>{' '}
                                                Insights history
                                            </span>
                                        </li>
                                    )}
                                {featureOrder.map((key) => (
                                    <li
                                        key={key}
                                        className={cn(
                                            'flex items-start gap-2',
                                            !plan.features[key] &&
                                                'text-muted-foreground',
                                        )}
                                    >
                                        {plan.features[key] ? (
                                            <Check className="mt-1 size-4 shrink-0 text-ok" />
                                        ) : (
                                            <Minus className="mt-1 size-4 shrink-0" />
                                        )}
                                        <span>
                                            {featureLabels[key]}
                                            {!plan.features[key] && (
                                                <span className="sr-only">
                                                    {' '}
                                                    (not included)
                                                </span>
                                            )}
                                        </span>
                                    </li>
                                ))}
                            </ul>

                            <div className="mt-auto pt-5">
                                {isCurrent ? (
                                    <Button
                                        variant="secondary"
                                        className="w-full"
                                        disabled
                                    >
                                        Your plan
                                    </Button>
                                ) : plan.is_default ? (
                                    canManage &&
                                    (subscription.state === 'active' ||
                                        subscription.state === 'trialing') && (
                                        <Button
                                            variant="secondary"
                                            className="w-full"
                                            data-test="billing-plan-free"
                                            onClick={onCancel}
                                        >
                                            Downgrade to {plan.name}
                                        </Button>
                                    )
                                ) : option && plan.is_offered ? (
                                    canManage && (
                                        <Button
                                            variant={
                                                bigger || !subscription.is_paid
                                                    ? 'default'
                                                    : 'secondary'
                                            }
                                            className="w-full"
                                            data-test="billing-plan-choose"
                                            disabled={
                                                blocked && !plan.trial_days
                                            }
                                            onClick={() =>
                                                onChoose(plan, option)
                                            }
                                        >
                                            {label}
                                        </Button>
                                    )
                                ) : null}
                                {blocked && option && plan.is_offered && (
                                    <p className="mt-2 text-center text-sm text-muted-foreground">
                                        Payments in {option.currency} are not
                                        set up yet.
                                        {plan.trial_days
                                            ? ' You can start the free trial.'
                                            : ''}
                                    </p>
                                )}
                            </div>
                        </motion.article>
                    );
                })}
            </div>
        </SettingsSection>
    );
}

/**
 * How many days back Insights shows on a plan: `null` is unlimited, 0 is
 * "the plan does not say". Nothing is counted against it, so it is not one
 * of the usage meters.
 */
function historyDays(plan: BillingPlan): number | null {
    const limits: Record<string, number | null | undefined> = plan.limits;
    const days = limits.insights_history_days;

    return days === undefined ? 0 : days;
}

/** How much cheaper a year is than twelve months, in whole percent. */
function yearlySaving(monthMinor: number, yearMinor: number): number {
    if (monthMinor <= 0 || yearMinor >= monthMinor * 12) {
        return 0;
    }

    return Math.round((1 - yearMinor / (monthMinor * 12)) * 100);
}

/** A pill track with a raised active segment that slides between options. */
function Segmented({
    id,
    label,
    value,
    options,
    onChange,
}: {
    id: string;
    label: string;
    value: string;
    options: { value: string; label: string }[];
    onChange: (value: string) => void;
}) {
    return (
        <div
            role="radiogroup"
            aria-label={label}
            className="inline-flex h-11 items-center rounded-full border border-white/10 bg-panel-2 p-1"
        >
            {options.map((option) => {
                const active = option.value === value;

                return (
                    <button
                        key={option.value}
                        type="button"
                        role="radio"
                        aria-checked={active}
                        data-test={id}
                        data-value={option.value}
                        onClick={() => onChange(option.value)}
                        className={cn(
                            'relative h-9 rounded-full px-4 text-sm font-semibold transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                            active
                                ? 'text-background'
                                : 'text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {active && (
                            <motion.span
                                layoutId={id}
                                transition={spring}
                                className="absolute inset-0 rounded-full bg-foreground"
                            />
                        )}
                        <span className="relative">{option.label}</span>
                    </button>
                );
            })}
        </div>
    );
}
