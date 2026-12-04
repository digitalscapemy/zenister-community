import { router } from '@inertiajs/react';
import { CircleAlert, CircleCheck } from 'lucide-react';
import { useState } from 'react';
import { SocialProviderIcon } from '@/components/auth/brand-icons';
import { Button } from '@/components/ui/button';
import {
    SettingsRow,
    SettingsSection,
} from '@/components/zen/settings-section';
import { cn } from '@/lib/utils';
import { link, unlink } from '@/routes/social';
import type { ConnectedAccounts as ConnectedAccountsData } from '@/types';

export type Props = {
    connectedAccounts?: ConnectedAccountsData;
};

/**
 * Security settings: the Google and GitHub accounts the user can log in
 * with. Hidden when no provider is switched on and none is connected.
 */
export default function ConnectedAccounts({ connectedAccounts }: Props) {
    const [busy, setBusy] = useState<string | null>(null);

    const providers = connectedAccounts?.providers ?? [];
    const status = connectedAccounts?.status ?? null;
    const canDisconnect = connectedAccounts?.canDisconnect ?? false;

    if (providers.length === 0) {
        return null;
    }

    // Connecting leaves the app for the provider: the server answers with a full page redirect.
    const connect = (key: string) => {
        setBusy(key);
        router.post(link.url(key), {}, { onFinish: () => setBusy(null) });
    };

    const disconnect = (key: string) => {
        setBusy(key);
        router.delete(unlink.url(key), {
            preserveScroll: true,
            onFinish: () => setBusy(null),
        });
    };

    return (
        <SettingsSection
            title="Connected accounts"
            description="Log in with one click using an account you already have."
        >
            {status && (
                <p
                    role={status.type === 'error' ? 'alert' : 'status'}
                    className={cn(
                        'flex items-start gap-2.5 rounded-2xl border px-4 py-3 text-sm font-medium',
                        status.type === 'error'
                            ? 'border-bad/30 bg-bad/10 text-bad'
                            : 'border-ok/30 bg-ok/10 text-ok',
                    )}
                >
                    {status.type === 'error' ? (
                        <CircleAlert className="mt-0.5 size-4 shrink-0" />
                    ) : (
                        <CircleCheck className="mt-0.5 size-4 shrink-0" />
                    )}
                    <span>{status.message}</span>
                </p>
            )}

            <div className="grid gap-2">
                {providers.map((provider) => (
                    <SettingsRow
                        key={provider.key}
                        data-test={`connected-account-${provider.key}`}
                    >
                        <div className="flex min-w-0 items-center gap-4">
                            <div className="grid size-11 shrink-0 place-items-center rounded-xl bg-background">
                                <SocialProviderIcon
                                    provider={provider.key}
                                    className="size-5"
                                />
                            </div>
                            <div className="min-w-0">
                                <p className="text-[15px] font-semibold">
                                    {provider.name}
                                </p>
                                <p className="truncate text-sm text-muted-foreground">
                                    {provider.connected
                                        ? provider.email
                                            ? `Connected as ${provider.email}`
                                            : 'Connected'
                                        : 'Not connected'}
                                </p>
                            </div>
                        </div>

                        {provider.connected ? (
                            <Button
                                variant="outline"
                                className="shrink-0"
                                disabled={
                                    !canDisconnect || busy === provider.key
                                }
                                onClick={() => disconnect(provider.key)}
                            >
                                Disconnect
                            </Button>
                        ) : (
                            <Button
                                variant="secondary"
                                className="shrink-0"
                                disabled={busy === provider.key}
                                onClick={() => connect(provider.key)}
                            >
                                Connect
                            </Button>
                        )}
                    </SettingsRow>
                ))}
            </div>

            {!canDisconnect && providers.some((p) => p.connected) && (
                <p className="text-sm text-pretty text-muted-foreground">
                    This is the only way you can log in right now. Set a
                    password or add a passkey before you disconnect it.
                </p>
            )}
        </SettingsSection>
    );
}
