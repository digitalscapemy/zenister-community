import { motion } from 'motion/react';
import { SettingsSection } from '@/components/zen/settings-section';
import { amount, limitLabels } from '@/features/billing/format';
import { fadeUp, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type {
    EntitlementLimitKey,
    EntitlementsSummary,
} from '@/types/entitlements';

const order: EntitlementLimitKey[] = [
    'channels',
    'members',
    'posts_per_month',
    'media_storage_bytes',
    'active_flows',
    'api_calls_per_month',
];

/**
 * What it means to be over a limit (after a plan ended or was downgraded).
 * Nothing is deleted; the notice above the meters says what was paused.
 */
const overText: Record<EntitlementLimitKey, string> = {
    channels: 'More than this plan includes: the newest channels are paused.',
    members:
        'More than this plan includes: everyone keeps access, nobody new can be invited.',
    posts_per_month:
        'More than this plan includes: scheduled posts beyond it are on hold.',
    media_storage_bytes:
        'More than this plan includes: your files stay, new uploads wait for room.',
    active_flows:
        'More than this plan includes: the newest flows were switched off.',
    api_calls_per_month: 'Limit reached.',
};

/** Usage against each limit of the plan. A meter at 80% or more is marked. */
export function UsageMeters({ usage }: { usage: EntitlementsSummary }) {
    return (
        <SettingsSection
            title="Usage"
            description="What this workspace uses of what its plan allows. Monthly counts start again on the first of the month, in the workspace's timezone."
        >
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                {order.map((key) => {
                    const limit = usage.limits[key];

                    if (!limit) {
                        return null;
                    }

                    const unlimited = limit.allowed === null;
                    const off = limit.allowed === 0;
                    const share = unlimited
                        ? 0
                        : Math.min(1, limit.used / Math.max(1, limit.allowed!));
                    const full = !unlimited && !off && share >= 1;
                    // More than the plan includes: what happens is explained above the meters.
                    const over =
                        !unlimited && !off && limit.used > limit.allowed!;
                    const near = !unlimited && !off && share >= 0.8;

                    return (
                        <motion.div
                            key={key}
                            variants={fadeUp}
                            data-test="billing-meter"
                            data-limit={key}
                            data-near={near || undefined}
                            className={cn(
                                'rounded-2xl border bg-panel-2 p-4',
                                near ? 'border-warn/40' : 'border-white/10',
                            )}
                        >
                            <div className="flex items-baseline justify-between gap-3">
                                <p className="text-[15px] font-medium">
                                    {limitLabels[key]}
                                </p>
                                <p className="font-mono text-sm text-muted-foreground">
                                    <span
                                        className={cn(
                                            'font-semibold text-foreground',
                                            near && 'text-warn',
                                        )}
                                    >
                                        {amount(key, limit.used)}
                                    </span>
                                    {' / '}
                                    {unlimited
                                        ? 'unlimited'
                                        : amount(key, limit.allowed!)}
                                </p>
                            </div>
                            <div
                                role="meter"
                                aria-label={limitLabels[key]}
                                aria-valuemin={0}
                                aria-valuemax={
                                    unlimited
                                        ? undefined
                                        : (limit.allowed ?? undefined)
                                }
                                aria-valuenow={limit.used}
                                className="mt-3 h-2 overflow-hidden rounded-full bg-white/10"
                            >
                                <motion.div
                                    initial={{ width: 0 }}
                                    animate={{
                                        width: `${Math.round(share * 100)}%`,
                                    }}
                                    transition={spring}
                                    className="h-full rounded-full"
                                    style={{
                                        background: near
                                            ? 'var(--color-warn)'
                                            : 'linear-gradient(90deg, #ffb347, var(--color-plan))',
                                    }}
                                />
                            </div>
                            <p className="mt-2 text-sm text-muted-foreground">
                                {off
                                    ? 'Not part of this plan.'
                                    : unlimited
                                      ? 'No limit on this plan.'
                                      : over
                                        ? overText[key]
                                        : full
                                          ? 'Limit reached.'
                                          : near
                                            ? 'Almost at the limit.'
                                            : `${amount(key, limit.remaining ?? 0)} left.`}
                                {(off || full || near) && (
                                    <>
                                        {' '}
                                        <a
                                            href="#plans"
                                            data-test="billing-meter-upgrade"
                                            className="font-semibold text-foreground underline underline-offset-4 outline-none hover:text-primary focus-visible:ring-2 focus-visible:ring-foreground"
                                        >
                                            {off ? 'See plans' : 'Upgrade'}
                                        </a>
                                    </>
                                )}
                            </p>
                        </motion.div>
                    );
                })}
            </div>
        </SettingsSection>
    );
}
