import { Form, Head } from '@inertiajs/react';
import { motion } from 'motion/react';
import TextLink from '@/components/text-link';
import { Spinner } from '@/components/ui/spinner';
import { PillButton, StatusNote, focusRing } from '@/components/zen/form';
import { fadeUp } from '@/lib/motion';
import { logout } from '@/routes';
import { send } from '@/routes/verification';

export default function VerifyEmail({ status }: { status?: string }) {
    return (
        <>
            <Head title="Email verification" />

            {status === 'verification-link-sent' && (
                <StatusNote>
                    A new verification link has been sent to the email address
                    you provided during registration.
                </StatusNote>
            )}

            <Form {...send.form()} className="flex flex-col gap-5 text-center">
                {({ processing }) => (
                    <>
                        <motion.div variants={fadeUp}>
                            <PillButton disabled={processing}>
                                {processing && <Spinner />}
                                Resend verification email
                            </PillButton>
                        </motion.div>

                        <motion.div variants={fadeUp}>
                            <TextLink
                                href={logout()}
                                className={`text-[15px] ${focusRing}`}
                            >
                                Log out
                            </TextLink>
                        </motion.div>
                    </>
                )}
            </Form>
        </>
    );
}

VerifyEmail.layout = {
    title: 'Check your',
    accent: 'inbox',
    description:
        'Please verify your email address by clicking the link we just emailed to you.',
};
