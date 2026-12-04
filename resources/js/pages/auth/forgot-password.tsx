import { Form, Head } from '@inertiajs/react';
import { motion } from 'motion/react';
import Turnstile from '@/components/auth/turnstile';
import TextLink from '@/components/text-link';
import { Spinner } from '@/components/ui/spinner';
import {
    Field,
    PillButton,
    StatusNote,
    ZenInput,
    focusRing,
} from '@/components/zen/form';
import { fadeUp } from '@/lib/motion';
import { login } from '@/routes';
import { email } from '@/routes/password';

type Props = {
    status?: string;
    /** Null while the Turnstile check is switched off. */
    turnstileSiteKey?: string | null;
};

export default function ForgotPassword({ status, turnstileSiteKey }: Props) {
    return (
        <>
            <Head title="Forgot password" />

            {status && <StatusNote>{status}</StatusNote>}

            <Form {...email.form()} className="flex flex-col gap-5">
                {({ processing, errors }) => (
                    <>
                        <Field
                            label="Email address"
                            htmlFor="email"
                            error={errors.email}
                        >
                            <ZenInput
                                id="email"
                                type="email"
                                name="email"
                                autoComplete="off"
                                autoFocus
                                placeholder="email@example.com"
                                aria-invalid={!!errors.email}
                            />
                        </Field>

                        <Turnstile
                            siteKey={turnstileSiteKey}
                            busy={processing}
                        />

                        <motion.div variants={fadeUp}>
                            <PillButton
                                disabled={processing}
                                data-test="email-password-reset-link-button"
                            >
                                {processing && <Spinner />}
                                Email password reset link
                            </PillButton>
                        </motion.div>
                    </>
                )}
            </Form>

            <motion.div
                variants={fadeUp}
                className="space-x-1 text-center text-[15px] text-muted-foreground"
            >
                <span>Or, return to</span>
                <TextLink href={login()} className={focusRing}>
                    log in
                </TextLink>
            </motion.div>
        </>
    );
}

ForgotPassword.layout = {
    title: 'Forgot your',
    accent: 'password?',
    description: 'Enter your email and we will send you a link to reset it.',
};
