import { Form, usePage } from '@inertiajs/react';
import { useRef } from 'react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Field, ZenInput, ZenPasswordInput } from '@/components/zen/form';
import { SettingsSection } from '@/components/zen/settings-section';

type Props = {
    /** False for accounts created with Google or GitHub: they confirm by typing their email address. */
    hasPassword: boolean;
};

export default function DeleteUser({ hasPassword }: Props) {
    const { auth } = usePage().props;
    const confirmInput = useRef<HTMLInputElement>(null);

    return (
        <SettingsSection
            tone="danger"
            title="Delete account"
            description="Deletes your account and everything in it for good. This cannot be undone."
            action={
                <Dialog>
                    <DialogTrigger asChild>
                        <Button
                            variant="destructive"
                            data-test="delete-user-button"
                        >
                            Delete account
                        </Button>
                    </DialogTrigger>
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>Delete your account?</DialogTitle>
                            <DialogDescription>
                                Your account and all of its data will be
                                permanently deleted.{' '}
                                {hasPassword
                                    ? 'Enter your password to confirm.'
                                    : `Type your email address (${auth.user.email}) to confirm.`}
                            </DialogDescription>
                        </DialogHeader>

                        <Form
                            {...ProfileController.destroy.form()}
                            options={{ preserveScroll: true }}
                            onError={() => confirmInput.current?.focus()}
                            resetOnSuccess
                            className="grid gap-6"
                        >
                            {({ resetAndClearErrors, processing, errors }) => (
                                <>
                                    {hasPassword ? (
                                        <Field
                                            label="Password"
                                            htmlFor="delete-account-password"
                                            error={errors.password}
                                        >
                                            <ZenPasswordInput
                                                id="delete-account-password"
                                                name="password"
                                                ref={confirmInput}
                                                placeholder="Your password"
                                                autoComplete="current-password"
                                                aria-invalid={Boolean(
                                                    errors.password,
                                                )}
                                            />
                                        </Field>
                                    ) : (
                                        <Field
                                            label="Email address"
                                            htmlFor="delete-account-email"
                                            error={errors.email}
                                        >
                                            <ZenInput
                                                id="delete-account-email"
                                                type="email"
                                                name="email"
                                                ref={confirmInput}
                                                placeholder={auth.user.email}
                                                autoComplete="off"
                                                aria-invalid={Boolean(
                                                    errors.email,
                                                )}
                                            />
                                        </Field>
                                    )}

                                    <DialogFooter>
                                        <DialogClose asChild>
                                            <Button
                                                variant="secondary"
                                                onClick={() =>
                                                    resetAndClearErrors()
                                                }
                                            >
                                                Keep my account
                                            </Button>
                                        </DialogClose>

                                        <Button
                                            variant="destructive"
                                            disabled={processing}
                                            asChild
                                        >
                                            <button
                                                type="submit"
                                                data-test="confirm-delete-user-button"
                                            >
                                                Delete account
                                            </button>
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            }
        />
    );
}
