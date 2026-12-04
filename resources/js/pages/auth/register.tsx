import { Form, Head } from '@inertiajs/react';
import { motion } from 'motion/react';
import SocialSignIn, { ConsentNote } from '@/components/auth/social-sign-in';
import Turnstile from '@/components/auth/turnstile';
import TeamInvitationAlert from '@/components/team-invitation-alert';
import TextLink from '@/components/text-link';
import { Spinner } from '@/components/ui/spinner';
import {
    Field,
    FieldError,
    PillButton,
    ZenInput,
    ZenPasswordInput,
    focusRing,
} from '@/components/zen/form';
import { fadeUp } from '@/lib/motion';
import { login } from '@/routes';
import { store } from '@/routes/register';
import type { TeamInvitationContext } from '@/types';

type Props = {
    passwordRules: string;
    teamInvitation?: TeamInvitationContext | null;
    /** Null while the Turnstile check is switched off. */
    turnstileSiteKey?: string | null;
};

export default function Register({
    passwordRules,
    teamInvitation,
    turnstileSiteKey,
}: Props) {
    return (
        <>
            <Head title="Register" />

            {teamInvitation && (
                <TeamInvitationAlert
                    invitation={teamInvitation}
                    action="Register"
                />
            )}

            {/* Slot: "Continue with Google / GitHub" buttons go here, above the email form. */}
            <SocialSignIn />

            <Form
                {...store.form()}
                resetOnSuccess={['password', 'password_confirmation']}
                disableWhileProcessing
                className="flex flex-col gap-5"
            >
                {({ processing, errors }) => (
                    <>
                        <Field label="Name" htmlFor="name" error={errors.name}>
                            <ZenInput
                                id="name"
                                type="text"
                                required
                                autoFocus
                                tabIndex={1}
                                autoComplete="name"
                                name="name"
                                placeholder="Full name"
                                aria-invalid={!!errors.name}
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
                                required
                                tabIndex={2}
                                autoComplete="email"
                                name="email"
                                placeholder="email@example.com"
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
                                required
                                tabIndex={3}
                                autoComplete="new-password"
                                name="password"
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
                                required
                                tabIndex={4}
                                autoComplete="new-password"
                                name="password_confirmation"
                                placeholder="Confirm password"
                                passwordrules={passwordRules}
                                aria-invalid={!!errors.password_confirmation}
                            />
                        </Field>

                        {/* Pressing "Create account" is the consent; the note says so under it. */}
                        <input type="hidden" name="terms" value="1" />
                        <FieldError message={errors.terms} />

                        <Turnstile
                            siteKey={turnstileSiteKey}
                            busy={processing}
                        />

                        <motion.div variants={fadeUp} className="mt-1">
                            <PillButton
                                type="submit"
                                tabIndex={5}
                                data-test="register-user-button"
                            >
                                {processing && <Spinner />}
                                Create account
                            </PillButton>
                        </motion.div>

                        <ConsentNote />

                        <motion.div
                            variants={fadeUp}
                            className="text-center text-[15px] text-muted-foreground"
                        >
                            Already have an account?{' '}
                            <TextLink
                                href={
                                    teamInvitation
                                        ? login.url({
                                              query: {
                                                  invitation:
                                                      teamInvitation.code,
                                              },
                                          })
                                        : login()
                                }
                                data-test="team-invitation-login-link"
                                tabIndex={6}
                                className={focusRing}
                            >
                                Log in
                            </TextLink>
                        </motion.div>
                    </>
                )}
            </Form>
        </>
    );
}

Register.layout = {
    title: 'Create your',
    accent: 'account',
    description:
        'Plan and schedule your posts, and keep every channel in one place.',
};
