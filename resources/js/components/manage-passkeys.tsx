import { router } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { destroy } from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyRegistrationController';
import PasskeyItem from '@/components/passkey-item';
import PasskeyRegistration from '@/components/passkey-register';
import { SettingsSection } from '@/components/zen/settings-section';
import type { Passkey } from '@/types/auth';

export type Props = {
    canManagePasskeys?: boolean;
    passkeys?: Passkey[];
};

const EmptyState = () => {
    return (
        <div className="flex items-center gap-4 rounded-2xl border border-dashed border-white/15 p-4">
            <div className="grid size-11 shrink-0 place-items-center rounded-xl bg-panel-2">
                <KeyRound className="size-5 text-muted-foreground" />
            </div>
            <div>
                <p className="text-[15px] font-semibold">No passkeys yet</p>
                <p className="text-sm text-muted-foreground">
                    Add one to log in with your fingerprint, face or device PIN.
                </p>
            </div>
        </div>
    );
};

export default function ManagePasskeys(props: Props) {
    const passkeys = props.passkeys ?? [];

    const handleDelete = (id: number, onError: () => void) => {
        router.delete(destroy.url(id), {
            preserveScroll: true,
            onError,
        });
    };

    const handleRegisterSuccess = () => {
        router.reload();
    };

    if (!(props.canManagePasskeys ?? false)) {
        return null;
    }

    return (
        <SettingsSection
            title="Passkeys"
            description="Log in without a password, using this device."
        >
            {passkeys.length > 0 ? (
                <div className="grid gap-2">
                    {passkeys.map((passkey) => (
                        <PasskeyItem
                            key={passkey.id}
                            passkey={passkey}
                            onDelete={handleDelete}
                        />
                    ))}
                </div>
            ) : (
                <EmptyState />
            )}

            <PasskeyRegistration onSuccess={handleRegisterSuccess} />
        </SettingsSection>
    );
}
