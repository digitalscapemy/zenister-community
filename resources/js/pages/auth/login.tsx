import { Form, Head } from '@inertiajs/react';
import { motion } from 'motion/react';
import SocialSignIn, { ConsentNote } from '@/components/auth/social-sign-in';
import TeamInvitationAlert from '@/components/team-invitation-alert';
import TextLink from '@/components/text-link';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import {
    Field,
    PillButton,
    StatusNote,
    ZenInput,
    ZenPasswordInput,
    focusRing,
} from '@/components/zen/form';
import { fadeUp } from '@/lib/motion';
import { register } from '@/routes';
import { store } from '@/routes/login';
import { request } from '@/routes/password';
import type { TeamInvitationContext } from '@/types';

type Props = {
    status?: string;
    canResetPassword: boolean;
    teamInvitation?: TeamInvitationContext | null;
};

export default function Login({
    status,
    canResetPassword,
    teamInvitation,
}: Props) {
    return (
        <>
            <Head title="Log in" />

            {status && <StatusNote>{status}</StatusNote>}

            {teamInvitation && (
                <TeamInvitationAlert
                    invitation={teamInvitation}
                    action="Log in"
                />
            )}

            {/* Slot: "Continue with Google / GitHub" buttons go here, above the email form. */}
            <SocialSignIn />

            <Form
                {...store.form()}
                resetOnSuccess={['password']}
                className="flex flex-col gap-5"
            >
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
                                required
                                autoFocus
                                tabIndex={1}
                                autoComplete="email"
                                placeholder="email@example.com"
                                aria-invalid={!!errors.email}
                            />
                        </Field>

                        <Field
                            label="Password"
                            htmlFor="password"
                            error={errors.password}
                            aside={
                                canResetPassword && (
                                    <TextLink
                                        href={request()}
                                        className={`text-sm ${focusRing}`}
                                        tabIndex={5}
                                    >
                                        Forgot password?
                                    </TextLink>
                                )
                            }
                        >
                            <ZenPasswordInput
                                id="password"
                                name="password"
                                required
                                tabIndex={2}
                                autoComplete="current-password"
                                placeholder="Password"
                                aria-invalid={!!errors.password}
                            />
                        </Field>

                        <motion.div
                            variants={fadeUp}
                            className="flex items-center gap-3"
                        >
                            <Checkbox
                                id="remember"
                                name="remember"
                                tabIndex={3}
                                className="size-5 rounded-md border-white/20 bg-panel-2 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80"
                            />
                            <Label htmlFor="remember" className="text-[15px]">
                                Remember me
                            </Label>
                        </motion.div>

                        <motion.div variants={fadeUp}>
                            <PillButton
                                type="submit"
                                tabIndex={4}
                                disabled={processing}
                                data-test="login-button"
                            >
                                {processing && <Spinner />}
                                Log in
                            </PillButton>
                        </motion.div>

                        <ConsentNote />

                        <motion.div
                            variants={fadeUp}
                            className="text-center text-[15px] text-muted-foreground"
                        >
                            Don't have an account?{' '}
                            <TextLink
                                href={register({
                                    query: {
                                        invitation: teamInvitation?.code,
                                    },
                                })}
                                data-test="register-link"
                                tabIndex={5}
                                className={focusRing}
                            >
                                Sign up
                            </TextLink>
                        </motion.div>
                    </>
                )}
            </Form>
        </>
    );
}

Login.layout = {
    title: 'Welcome',
    accent: 'back',
    description:
        'Log in to plan your posts, answer your inbox and see how they did.',
};
