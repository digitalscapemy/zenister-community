import type { UrlMethodPair } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { KeyRound } from 'lucide-react';
import { motion } from 'motion/react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { FieldError } from '@/components/zen/form';
import { fadeUp } from '@/lib/motion';

type Props = {
    routes?: {
        options: UrlMethodPair;
        submit: UrlMethodPair;
    };
    label?: string;
    loadingLabel?: string;
    separator?: string;
};

export default function PasskeyVerify({
    routes,
    label,
    loadingLabel,
    separator,
}: Props = {}) {
    const { verify, isLoading, error, isSupported } = usePasskeyVerify({
        ...(routes && {
            routes: {
                options: routes.options.url,
                submit: routes.submit.url,
            },
        }),
        onSuccess: (response) => {
            router.visit(response.redirect ?? '/plan');
        },
    });

    if (!isSupported) {
        return null;
    }

    return (
        <motion.div variants={fadeUp} className="grid gap-5">
            <div className="grid gap-2">
                <Button
                    type="button"
                    variant="outline"
                    className="h-12 w-full rounded-full border-white/15 bg-panel-2 text-base font-semibold shadow-none transition-[transform,background-color] hover:scale-[1.015] hover:bg-accent focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 active:scale-[0.98]"
                    onClick={verify}
                    disabled={isLoading}
                >
                    {isLoading ? <Spinner /> : <KeyRound className="size-5" />}
                    {isLoading
                        ? (loadingLabel ?? 'Authenticating...')
                        : (label ?? 'Sign in with a passkey')}
                </Button>
                <FieldError
                    message={error ?? undefined}
                    className="justify-center"
                />
            </div>

            <div className="flex items-center gap-3 text-xs font-semibold tracking-[0.08em] text-muted-foreground uppercase">
                <span className="h-px flex-1 bg-white/10" />
                {separator ?? 'Or continue with email'}
                <span className="h-px flex-1 bg-white/10" />
            </div>
        </motion.div>
    );
}
