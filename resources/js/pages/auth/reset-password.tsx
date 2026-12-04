import { Form, Head } from '@inertiajs/react';
import { motion } from 'motion/react';
import { Spinner } from '@/components/ui/spinner';
import {
    Field,
    PillButton,
    ZenInput,
    ZenPasswordInput,
} from '@/components/zen/form';
import { fadeUp } from '@/lib/motion';
import { update } from '@/routes/password';

type Props = {
    token: string;
    email: string;
    passwordRules: string;
};

export default function ResetPassword({ token, email, passwordRules }: Props) {
    return (
        <>
            <Head title="Reset password" />

            <Form
                {...update.form()}
                transform={(data) => ({ ...data, token, email })}
                resetOnSuccess={['password', 'password_confirmation']}
                className="flex flex-col gap-5"
            >
                {({ processing, errors }) => (
                    <>
                        <Field
                            label="Email"
                            htmlFor="email"
                            error={errors.email}
                        >
                            <ZenInput
                                id="email"
                                type="email"
                                name="email"
                                autoComplete="email"
                                value={email}
                                className="text-muted-foreground"
                                readOnly
                                aria-invalid={!!errors.email}
                            />
                        </Field>

                        <Field
                            label="Password"
                            htmlFor="password"
                            error={errors.password}
                        >
                            <ZenPasswordInput
                                id="password"
                                name="password"
                                autoComplete="new-password"
                                autoFocus
                                placeholder="Password"
                                passwordrules={passwordRules}
                                aria-invalid={!!errors.password}
                            />
                        </Field>

                        <Field
                            label="Confirm password"
                            htmlFor="password_confirmation"
                            error={errors.password_confirmation}
                        >
                            <ZenPasswordInput
                                id="password_confirmation"
                                name="password_confirmation"
                                autoComplete="new-password"
                                placeholder="Confirm password"
                                passwordrules={passwordRules}
                                aria-invalid={!!errors.password_confirmation}
                            />
                        </Field>

                        <motion.div variants={fadeUp} className="mt-1">
                            <PillButton
                                type="submit"
                                disabled={processing}
                                data-test="reset-password-button"
                            >
                                {processing && <Spinner />}
                                Reset password
                            </PillButton>
                        </motion.div>
                    </>
                )}
            </Form>
        </>
    );
}

ResetPassword.layout = {
    title: 'Choose a new',
    accent: 'password',
    description: 'Enter your new password below, then log in with it.',
};
