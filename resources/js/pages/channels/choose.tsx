import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Check, CircleAlert } from 'lucide-react';
import { motion } from 'motion/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import AccountSelectionController from '@/actions/App/Http/Controllers/Channels/AccountSelectionController';
import { Button } from '@/components/ui/button';
import { PageTitle } from '@/components/zen/page-title';
import { PlatformIcon } from '@/components/zen/platform-icon';
import { Screen } from '@/components/zen/screen';
import { fadeUp, stagger } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type {
    AccountCandidate,
    AccountSelection,
    ChannelLimitLeft,
} from '@/types';

type Props = {
    selection: AccountSelection;
    accounts: AccountCandidate[];
    limit: ChannelLimitLeft;
};

function initials(name: string): string {
    return name
        .split(/\s+/)
        .slice(0, 2)
        .map((word) => word[0]?.toUpperCase() ?? '')
        .join('');
}

function plural(count: number, word: string): string {
    return `${count} ${word}${count === 1 ? '' : 's'}`;
}

/** After a sign-in that returned several accounts: pick which become channels. */
export default function ChooseAccounts({ selection, accounts, limit }: Props) {
    const { currentTeam } = usePage().props;
    const workspace = currentTeam?.slug ?? '';
    const args = { current_team: workspace, selection: selection.id };

    const form = useForm<{ accounts: string[] }>({ accounts: [] });
    const [cancelling, setCancelling] = useState(false);

    const chosen = new Set(form.data.accounts);
    const fresh = accounts.filter((account) => !account.connected);
    const chosenFresh = fresh.filter((account) =>
        chosen.has(account.id),
    ).length;
    const left =
        limit.remaining === null
            ? null
            : Math.max(0, limit.remaining - chosenFresh);
    const full = left !== null && left === 0;
    const fits =
        limit.remaining === null
            ? fresh
            : fresh.slice(0, Math.max(0, limit.remaining));
    const allChosen =
        fits.length > 0 && fits.every((account) => chosen.has(account.id));

    const toggle = (account: AccountCandidate) => {
        const next = new Set(chosen);

        if (next.has(account.id)) {
            next.delete(account.id);
        } else if (account.connected || !full) {
            next.add(account.id);
        }

        form.setData('accounts', [...next]);
        form.clearErrors('accounts');
    };

    const toggleAll = () => {
        const kept = accounts
            .filter((account) => account.connected && chosen.has(account.id))
            .map((account) => account.id);

        form.setData(
            'accounts',
            allChosen ? kept : [...kept, ...fits.map((account) => account.id)],
        );
        form.clearErrors('accounts');
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(AccountSelectionController.store(args).url);
    };

    const cancel = () => {
        setCancelling(true);
        router.delete(AccountSelectionController.destroy(args).url, {
            onFinish: () => setCancelling(false),
        });
    };

    const slots =
        left === null
            ? 'No channel limit on your plan'
            : limit.remaining === 0
              ? `All ${limit.allowed} channels of your plan are in use`
              : `${left} of ${limit.allowed} channel ${left === 1 ? 'slot' : 'slots'} left`;

    return (
        <>
            <Head title="Choose accounts" />
            <Screen section="channels">
                <PageTitle lead="Choose" accent="accounts">
                    <span
                        data-test="selection-slots"
                        className={cn(
                            'inline-flex min-h-11 items-center gap-2.5 rounded-full border border-white/10 bg-panel/85 px-4 py-2 text-sm font-semibold backdrop-blur-xl',
                            full && 'border-warn/50 text-warn',
                        )}
                    >
                        {slots}
                    </span>
                </PageTitle>

                <motion.p
                    variants={fadeUp}
                    className="-mt-3 max-w-[62ch] text-[17px] text-pretty text-muted-foreground"
                >
                    {selection.platformName} gave access to{' '}
                    {plural(accounts.length, 'account')}. Pick the ones to
                    connect to this workspace. Each becomes its own channel.
                </motion.p>

                <form onSubmit={submit} className="flex flex-col gap-6">
                    {fits.length > 1 && (
                        <motion.div variants={fadeUp}>
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                data-test="select-all"
                                onClick={toggleAll}
                            >
                                {allChosen
                                    ? 'Clear selection'
                                    : fits.length === fresh.length
                                      ? 'Select all'
                                      : `Select the first ${fits.length}`}
                            </Button>
                        </motion.div>
                    )}

                    <motion.ul
                        variants={stagger}
                        className="grid grid-cols-1 gap-3 md:grid-cols-2"
                    >
                        {accounts.map((account) => {
                            const checked = chosen.has(account.id);

                            return (
                                <AccountRow
                                    key={account.id}
                                    account={account}
                                    platform={selection.platform}
                                    checked={checked}
                                    blocked={
                                        !checked && !account.connected && full
                                    }
                                    onToggle={() => toggle(account)}
                                />
                            );
                        })}
                    </motion.ul>

                    {form.errors.accounts && (
                        <p
                            role="alert"
                            data-test="selection-error"
                            className="flex items-start gap-2.5 rounded-2xl border border-bad/40 bg-bad/10 px-4 py-3 text-[15px] font-medium text-pretty text-bad"
                        >
                            <CircleAlert className="mt-0.5 size-5 shrink-0" />
                            {form.errors.accounts}
                        </p>
                    )}

                    {full && fresh.length > chosenFresh && (
                        <p
                            data-test="selection-limit-note"
                            className="rounded-2xl border border-warn/40 bg-warn/10 px-4 py-3 text-[15px] font-medium text-pretty text-warn"
                        >
                            {limit.remaining === 0
                                ? 'Your plan has no free channel slot. Upgrade the plan or disconnect a channel to add another.'
                                : 'That is every free channel slot of your plan. Unselect an account to pick a different one.'}
                        </p>
                    )}

                    <motion.div
                        variants={fadeUp}
                        className="z-10 flex items-center gap-3 rounded-[22px] border border-white/10 bg-panel/95 p-3 backdrop-blur-xl sm:sticky sm:bottom-4"
                    >
                        <Button
                            type="submit"
                            size="lg"
                            data-test="connect-selected"
                            disabled={
                                chosen.size === 0 ||
                                form.processing ||
                                cancelling
                            }
                            className="min-w-0 flex-1 sm:flex-none"
                        >
                            {chosen.size === 0
                                ? 'Connect accounts'
                                : `Connect ${plural(chosen.size, 'account')}`}
                        </Button>
                        <Button
                            type="button"
                            size="lg"
                            variant="ghost"
                            data-test="cancel-selection"
                            disabled={form.processing || cancelling}
                            onClick={cancel}
                        >
                            Cancel
                        </Button>
                        <span className="ml-auto hidden text-sm text-muted-foreground md:block">
                            Nothing is connected until you confirm.
                        </span>
                    </motion.div>
                </form>
            </Screen>
        </>
    );
}

function AccountRow({
    account,
    platform,
    checked,
    blocked,
    onToggle,
}: {
    account: AccountCandidate;
    platform: string;
    checked: boolean;
    blocked: boolean;
    onToggle: () => void;
}) {
    const [avatarFailed, setAvatarFailed] = useState(false);
    const detail = [account.handle, account.kind].filter(Boolean).join(' · ');

    return (
        <motion.li variants={fadeUp} className="min-w-0">
            <label
                data-test="account-option"
                className={cn(
                    'flex min-h-[84px] cursor-pointer items-center gap-3.5 rounded-[22px] border border-white/10 bg-panel/85 p-4 backdrop-blur-xl transition-colors',
                    'has-focus-visible:ring-2 has-focus-visible:ring-foreground',
                    checked
                        ? 'border-(--c) bg-(--c)/10'
                        : 'hover:border-white/25',
                    blocked && 'cursor-not-allowed opacity-50',
                )}
            >
                <input
                    type="checkbox"
                    name="accounts[]"
                    value={account.id}
                    checked={checked}
                    disabled={blocked}
                    onChange={onToggle}
                    className="sr-only"
                />
                <span className="relative shrink-0">
                    {account.avatarUrl && !avatarFailed ? (
                        <img
                            src={account.avatarUrl}
                            alt=""
                            referrerPolicy="no-referrer"
                            onError={() => setAvatarFailed(true)}
                            className="size-14 rounded-full bg-panel-2 object-cover"
                        />
                    ) : (
                        <span
                            aria-hidden
                            className="grid size-14 place-items-center rounded-full bg-panel-2 font-display text-lg font-extrabold text-muted-foreground"
                        >
                            {initials(account.name)}
                        </span>
                    )}
                    <PlatformIcon
                        platform={platform}
                        size="sm"
                        className="absolute -right-1 -bottom-1 ring-2 ring-panel"
                    />
                </span>

                <span className="min-w-0 flex-1">
                    <span className="block truncate font-display text-lg leading-tight font-extrabold tracking-[-0.02em]">
                        {account.name}
                    </span>
                    {detail && (
                        <span className="block truncate text-sm text-muted-foreground">
                            {detail}
                        </span>
                    )}
                    {account.connected && (
                        <span
                            data-test="account-connected"
                            className="mt-1 block text-[13px] font-semibold text-pretty text-ok"
                        >
                            Already connected. Select to renew its access.
                        </span>
                    )}
                </span>

                <span
                    aria-hidden
                    className={cn(
                        'grid size-7 shrink-0 place-items-center rounded-full border-2 transition-colors',
                        checked
                            ? 'border-(--c) bg-(--c) text-background'
                            : 'border-white/25',
                    )}
                >
                    {checked && <Check className="size-4" strokeWidth={3} />}
                </span>
            </label>
        </motion.li>
    );
}
