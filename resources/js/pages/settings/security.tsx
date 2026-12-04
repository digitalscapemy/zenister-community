import { Form, Head } from '@inertiajs/react';
import { ShieldAlert } from 'lucide-react';
import { useRef } from 'react';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import type { Props as ConnectedAccountsProps } from '@/components/connected-accounts';
import ConnectedAccounts from '@/components/connected-accounts';
import type { Props as ManagePasskeysProps } from '@/components/manage-passkeys';
import ManagePasskeys from '@/components/manage-passkeys';
import type { Props as ManageTwoFactorProps } from '@/components/manage-two-factor';
import ManageTwoFactor from '@/components/manage-two-factor';
import { Button } from '@/components/ui/button';
import { Field, ZenPasswordInput } from '@/components/zen/form';
import { SettingsSection } from '@/components/zen/settings-section';
import SettingsLayout from '@/layouts/settings/layout';

// oxfmt-ignore
type Props = {
    passwordRules: string;
    /** False for accounts created with Google or GitHub that have not set a password yet. */
    hasPassword: boolean;
    /** True for a superadmin who is kept out of /admin until they turn two-factor on. */
    adminTwoFactorRequired: boolean;
} & ConnectedAccountsProps &
    ManagePasskeysProps &
    ManageTwoFactorProps;

export default function Security(props: Props) {
    const passwordInput = useRef<HTMLInputElement>(null);
    const currentPasswordInput = useRef<HTMLInputElement>(null);

    return (
        <SettingsLayout
            lead="Keep it"
            accent="secure"
            description="Your password, connected accounts, two-factor codes and passkeys."
        >
            <Head title="Security settings" />

            {props.adminTwoFactorRequired && (
                <div
                    role="alert"
                    data-test="admin-two-factor-required"
                    className="flex items-start gap-2.5 rounded-2xl border border-warn/30 bg-warn/10 px-4 py-3 text-[15px] font-medium text-warn"
                >
                    <ShieldAlert className="mt-0.5 size-4 shrink-0" />
                    <span>
                        The admin panel needs two-factor authentication. Turn on
                        two-factor authentication below, or add a passkey, then
                        open the admin panel again.
                    </span>
                </div>
            )}

            <SettingsSection
                title={props.hasPassword ? 'Password' : 'Set a password'}
                description={
                    props.hasPassword
                        ? 'Use a long password that you do not use anywhere else.'
                        : 'You have no password yet. Set one to also log in with your email address.'
                }
            >
                <Form
                    {...SecurityController.update.form()}
                    options={{ preserveScroll: true }}
                    resetOnError={[
                        'password',
                        'password_confirmation',
                        'current_password',
                    ]}
                    resetOnSuccess
                    onError={(errors) => {
                        if (errors.password) {
                            passwordInput.current?.focus();
                        }

                        if (errors.current_password) {
                            currentPasswordInput.current?.focus();
                        }
                    }}
                    className="grid gap-5"
                >
                    {({ errors, processing, recentlySuccessful }) => (
                        <>
                            {props.hasPassword && (
                                <Field
                                    label="Current password"
                                    htmlFor="current_password"
                                    error={errors.current_password}
                                >
                                    <ZenPasswordInput
                                        id="current_password"
                                        ref={currentPasswordInput}
                                        name="current_password"
                                        autoComplete="current-password"
                                        placeholder="Current password"
                                        aria-invalid={Boolean(
                                            errors.current_password,
                                        )}
                                    />
                                </Field>
                            )}

                            <div className="grid gap-5 sm:grid-cols-2">
                                <Field
                                    label="New password"
                                    htmlFor="password"
                                    error={errors.password}
                                >
                                    <ZenPasswordInput
                                        id="password"
                                        ref={passwordInput}
                                        name="password"
                                        autoComplete="new-password"
                                        placeholder="New password"
                                        passwordrules={props.passwordRules}
                                        aria-invalid={Boolean(errors.password)}
                                    />
                                </Field>

                                <Field
                                    label="Confirm new password"
                                    htmlFor="password_confirmation"
                                    error={errors.password_confirmation}
                                >
                                    <ZenPasswordInput
                                        id="password_confirmation"
                                        name="password_confirmation"
                                        autoComplete="new-password"
                                        placeholder="New password again"
                                        passwordrules={props.passwordRules}
                                        aria-invalid={Boolean(
                                            errors.password_confirmation,
                                        )}
                                    />
                                </Field>
                            </div>

                            <div className="flex flex-wrap items-center gap-4">
                                <Button
                                    size="lg"
                                    disabled={processing}
                                    data-test="update-password-button"
                                >
                                    {props.hasPassword
                                        ? 'Update password'
                                        : 'Set password'}
                                </Button>
                                {recentlySuccessful && (
                                    <span
                                        role="status"
                                        className="text-sm font-medium text-ok"
                                    >
                                        Saved
                                    </span>
                                )}
                            </div>
                        </>
                    )}
                </Form>
            </SettingsSection>

            <ConnectedAccounts connectedAccounts={props.connectedAccounts} />

            <ManageTwoFactor
                canManageTwoFactor={props.canManageTwoFactor}
                requiresConfirmation={props.requiresConfirmation}
                twoFactorEnabled={props.twoFactorEnabled}
            />

            <ManagePasskeys
                canManagePasskeys={props.canManagePasskeys}
                passkeys={props.passkeys}
            />
        </SettingsLayout>
    );
}
