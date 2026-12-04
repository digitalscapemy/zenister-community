import { Head, router } from '@inertiajs/react';
import { Lock } from 'lucide-react';
import { useState } from 'react';
import { SettingsSection } from '@/components/zen/settings-section';
import type { NotificationKindPreference } from '@/features/notifications/types';
import SettingsLayout from '@/layouts/settings/layout';
import { cn } from '@/lib/utils';
import { update } from '@/routes/notification-preferences';

type Props = {
    kinds: NotificationKindPreference[];
};

type Channel = 'in_app' | 'email';

const channelNames: Record<Channel, string> = {
    in_app: 'In app',
    email: 'Email',
};

export default function Notifications({ kinds }: Props) {
    // What was just pressed and is on its way to the server, by `kind:channel`.
    const [pending, setPending] = useState<Record<string, boolean>>({});

    const groups: { name: string; kinds: NotificationKindPreference[] }[] = [];

    for (const kind of kinds) {
        const group = groups.find(({ name }) => name === kind.group);

        if (group) {
            group.kinds.push(kind);
        } else {
            groups.push({ name: kind.group, kinds: [kind] });
        }
    }

    const toggle = (
        kind: NotificationKindPreference,
        channel: Channel,
        on: boolean,
    ) => {
        const key = `${kind.kind}:${channel}`;

        setPending((current) => ({ ...current, [key]: on }));

        router.put(
            update().url,
            { preferences: { [kind.kind]: { [channel]: on } } },
            {
                preserveScroll: true,
                preserveState: true,
                // Saved or refused: what the server says is what shows.
                onFinish: () =>
                    setPending((current) => {
                        const rest = { ...current };
                        delete rest[key];

                        return rest;
                    }),
            },
        );
    };

    return (
        <SettingsLayout
            lead="Your"
            accent="notifications"
            description="Choose what Zenister tells you, in the app and by email. These are yours alone and apply in every workspace."
        >
            <Head title="Notification settings" />

            {groups.map((group) => (
                <SettingsSection key={group.name} title={group.name}>
                    <div className="grid grid-cols-[minmax(0,1fr)] gap-2">
                        <div
                            aria-hidden
                            className="grid grid-cols-[minmax(0,1fr)_64px_64px] gap-3 px-4 text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                        >
                            <span />
                            <span className="text-center">In app</span>
                            <span className="text-center">Email</span>
                        </div>

                        {group.kinds.map((kind) => (
                            <div
                                key={kind.kind}
                                data-test={`notification-kind-${kind.kind}`}
                                className="grid grid-cols-[minmax(0,1fr)_64px_64px] items-center gap-3 rounded-2xl border border-white/10 bg-panel-2 p-4"
                            >
                                <div className="min-w-0">
                                    <p className="text-base font-semibold text-pretty">
                                        {kind.label}
                                    </p>
                                    <p className="mt-0.5 text-sm text-pretty text-muted-foreground">
                                        {kind.description}
                                    </p>
                                </div>

                                {(['in_app', 'email'] as const).map(
                                    (channel) => {
                                        const has =
                                            channel === 'in_app'
                                                ? kind.has_in_app
                                                : kind.has_email;
                                        const locked =
                                            channel === 'email' &&
                                            kind.email_locked;

                                        return (
                                            <div
                                                key={channel}
                                                className="grid place-items-center"
                                            >
                                                {has ? (
                                                    <Toggle
                                                        label={`${kind.label}: ${channelNames[channel]}`}
                                                        on={
                                                            pending[
                                                                `${kind.kind}:${channel}`
                                                            ] ?? kind[channel]
                                                        }
                                                        locked={locked}
                                                        onChange={(on) =>
                                                            toggle(
                                                                kind,
                                                                channel,
                                                                on,
                                                            )
                                                        }
                                                    />
                                                ) : (
                                                    <span className="text-muted-foreground">
                                                        <span aria-hidden>
                                                            –
                                                        </span>
                                                        <span className="sr-only">
                                                            {`${kind.label}: not sent ${channel === 'in_app' ? 'in the app' : 'by email'}`}
                                                        </span>
                                                    </span>
                                                )}
                                            </div>
                                        );
                                    },
                                )}
                            </div>
                        ))}
                    </div>
                </SettingsSection>
            ))}

            <SettingsSection
                title="Always sent"
                description={
                    <>
                        Email marked with a lock cannot be switched off:
                        payments, plans that are ending, receipts and
                        invitations. The same goes for email about your account
                        itself, such as verifying your address and resetting
                        your password.
                    </>
                }
            />
        </SettingsLayout>
    );
}

type ToggleProps = {
    /** What it switches, for screen readers. */
    label: string;
    on: boolean;
    /** Always on: shown, but cannot be changed. */
    locked?: boolean;
    onChange: (on: boolean) => void;
};

function Toggle({ label, on, locked = false, onChange }: ToggleProps) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={on}
            aria-label={locked ? `${label} (always sent)` : label}
            title={locked ? 'Always sent' : undefined}
            disabled={locked}
            onClick={() => onChange(!on)}
            className="grid h-11 w-14 place-items-center rounded-full outline-none focus-visible:ring-2 focus-visible:ring-foreground disabled:cursor-not-allowed"
        >
            <span
                aria-hidden
                className={cn(
                    'relative h-6 w-11 rounded-full transition-colors',
                    on ? 'bg-plan' : 'bg-white/15',
                    locked && 'opacity-60',
                )}
            >
                <span
                    className={cn(
                        'absolute top-0.5 left-0.5 grid size-5 place-items-center rounded-full bg-white text-[#111] transition-transform',
                        on && 'translate-x-5',
                    )}
                >
                    {locked && <Lock className="size-3" strokeWidth={2.4} />}
                </span>
            </span>
        </button>
    );
}
