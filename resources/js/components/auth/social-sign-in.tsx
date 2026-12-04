import { usePage } from '@inertiajs/react';
import { motion } from 'motion/react';
import { SocialProviderIcon } from '@/components/auth/brand-icons';
import { FieldError } from '@/components/zen/form';
import { fadeUp } from '@/lib/motion';
import { privacy, terms } from '@/routes';
import { redirect } from '@/routes/social';
import type { TeamInvitationContext } from '@/types';

type Props = {
    /**
     * Show the "Or continue with email" line under the buttons. Turn it off
     * when the next block draws its own (the passkey button on the login page).
     */
    divider?: boolean;
};

/**
 * Google and GitHub side by side, above the email form on the login and
 * register pages. Only providers switched on in /admin are
 * shown; with none, this renders nothing.
 *
 * The buttons are plain links: signing in leaves the app for the provider,
 * so it must be a full page navigation, not an Inertia visit.
 */
export default function SocialSignIn({ divider = true }: Props) {
    const { socialProviders, errors, teamInvitation } = usePage<{
        teamInvitation?: TeamInvitationContext | null;
    }>().props;

    const providers = socialProviders ?? [];
    const error = errors?.social;

    if (providers.length === 0 && !error) {
        return null;
    }

    return (
        <motion.div variants={fadeUp} className="grid gap-5">
            <div
                className={
                    providers.length > 1
                        ? 'grid grid-cols-2 gap-3'
                        : 'grid gap-3'
                }
            >
                {providers.map((provider) => (
                    <a
                        key={provider.key}
                        href={redirect.url(provider.key, {
                            query: { invitation: teamInvitation?.code },
                        })}
                        data-test={`social-${provider.key}`}
                        aria-label={`Continue with ${provider.name}`}
                        className="inline-flex h-12 w-full min-w-0 items-center justify-center gap-2.5 rounded-full border border-white/15 bg-panel-2 px-4 text-base font-semibold transition-[transform,background-color] outline-none hover:scale-[1.015] hover:bg-accent focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 active:scale-[0.98]"
                    >
                        <SocialProviderIcon
                            provider={provider.key}
                            className="size-5 shrink-0"
                        />
                        <span className="truncate">
                            {providers.length > 1
                                ? provider.name
                                : `Continue with ${provider.name}`}
                        </span>
                    </a>
                ))}
                <FieldError
                    message={error}
                    className="col-span-full justify-center"
                />
            </div>

            {divider && providers.length > 0 && (
                <div className="flex items-center gap-3 text-xs font-semibold tracking-[0.08em] text-muted-foreground uppercase">
                    <span className="h-px flex-1 bg-white/10" />
                    Or continue with email
                    <span className="h-px flex-1 bg-white/10" />
                </div>
            )}
        </motion.div>
    );
}

/**
 * Under the main button of the login and register pages: pressing it, or a
 * provider button, is agreeing to the Terms.
 */
export function ConsentNote() {
    return (
        <motion.p
            variants={fadeUp}
            className="text-center text-[13px] leading-5 text-muted-foreground"
        >
            By continuing you agree to the{' '}
            <a
                href={terms.url()}
                target="_blank"
                rel="noreferrer"
                className="underline underline-offset-4"
            >
                Terms
            </a>{' '}
            and confirm that you have read the{' '}
            <a
                href={privacy.url()}
                target="_blank"
                rel="noreferrer"
                className="underline underline-offset-4"
            >
                Privacy Notice
            </a>
            .
        </motion.p>
    );
}
