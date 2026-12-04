import { Form, Head, Link, usePage } from '@inertiajs/react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import DataExport from '@/components/data-export';
import type { DataExportSummary } from '@/components/data-export';
import DeleteUser from '@/components/delete-user';
import { Button } from '@/components/ui/button';
import { Field, StatusNote, ZenInput, focusRing } from '@/components/zen/form';
import { SettingsSection } from '@/components/zen/settings-section';
import SettingsLayout from '@/layouts/settings/layout';
import { send } from '@/routes/verification';

type Props = {
    mustVerifyEmail: boolean;
    /** False for accounts created with Google or GitHub that have not set a password yet. */
    hasPassword: boolean;
    dataExport: DataExportSummary;
    status?: string;
};

export default function Profile({
    mustVerifyEmail,
    hasPassword,
    dataExport,
    status,
}: Props) {
    const { auth } = usePage().props;
    const unverified = mustVerifyEmail && auth.user.email_verified_at === null;

    return (
        <SettingsLayout
            lead="Your"
            accent="profile"
            description="How you appear to the people you work with."
        >
            <Head title="Profile settings" />

            <SettingsSection
                title="Name and email"
                description="Your email is also what you sign in with."
            >
                <Form
                    {...ProfileController.update.form()}
                    options={{ preserveScroll: true }}
                    className="grid gap-5"
                >
                    {({ processing, errors, recentlySuccessful }) => (
                        <>
                            <Field
                                label="Name"
                                htmlFor="name"
                                error={errors.name}
                            >
                                <ZenInput
                                    id="name"
                                    name="name"
                                    defaultValue={auth.user.name}
                                    required
                                    autoComplete="name"
                                    placeholder="Full name"
                                    aria-invalid={Boolean(errors.name)}
                                />
                            </Field>

                            <Field
                                label="Email address"
                                htmlFor="email"
                                error={errors.email}
                            >
                                <ZenInput
                                    id="email"
                                    type="email"
                                    name="email"
                                    defaultValue={auth.user.email}
                                    required
                                    autoComplete="username"
                                    placeholder="you@example.com"
                                    aria-invalid={Boolean(errors.email)}
                                />
                            </Field>

                            {unverified && (
                                <p className="text-[15px] text-muted-foreground">
                                    Your email address is not verified yet.{' '}
                                    <Link
                                        href={send()}
                                        as="button"
                                        className={`font-medium text-foreground underline underline-offset-4 ${focusRing}`}
                                    >
                                        Send the verification email again
                                    </Link>
                                </p>
                            )}

                            {status === 'verification-link-sent' && (
                                <StatusNote>
                                    A new verification link is on its way to
                                    your email address.
                                </StatusNote>
                            )}

                            <div className="flex flex-wrap items-center gap-4">
                                <Button
                                    size="lg"
                                    disabled={processing}
                                    data-test="update-profile-button"
                                >
                                    Save changes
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

            <DataExport summary={dataExport} />

            <DeleteUser hasPassword={hasPassword} />
        </SettingsLayout>
    );
}
