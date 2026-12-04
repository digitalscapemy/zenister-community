import { Check, Copy, KeyRound, X } from 'lucide-react';
import { motion } from 'motion/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import type { NewApiKey } from '@/features/api-keys/types';
import { useClipboard } from '@/hooks/use-clipboard';
import { fadeUp } from '@/lib/motion';

type Props = {
    apiKey: NewApiKey;
    onDismiss: () => void;
};

/** An API key, right after it was created. It is shown this once and never again. */
export function KeyReveal({ apiKey, onDismiss }: Props) {
    const [, copy] = useClipboard();
    const [copied, setCopied] = useState(false);

    const copyKey = async () => {
        if (await copy(apiKey.token)) {
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        }
    };

    return (
        <motion.section
            variants={fadeUp}
            initial="hidden"
            animate="show"
            exit={{ opacity: 0, y: -8 }}
            aria-label="New API key"
            data-test="api-key-reveal"
            className="rounded-[23px] bg-linear-to-br from-plan via-inbox to-flows p-px"
        >
            <div className="flex flex-col gap-4 rounded-[22px] bg-panel p-5 sm:p-7">
                <div className="flex items-start gap-3.5">
                    <span
                        aria-hidden
                        className="grid size-11 shrink-0 place-items-center rounded-full bg-linear-to-br from-plan to-inbox text-background"
                    >
                        <KeyRound className="size-5" />
                    </span>
                    <div className="min-w-0 flex-1">
                        <h2 className="font-display text-[22px] leading-tight font-extrabold tracking-[-0.02em]">
                            Copy your key now
                        </h2>
                        <p className="mt-1.5 max-w-[60ch] text-[15px] text-pretty text-muted-foreground">
                            This is the only time{' '}
                            <strong className="font-semibold text-foreground">
                                {apiKey.name}
                            </strong>{' '}
                            is shown in full. Keep it somewhere safe, like a
                            password: anyone who has it can act in this
                            workspace.
                        </p>
                    </div>
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label="Hide the key"
                        data-test="api-key-reveal-dismiss"
                        className="-mt-1 -mr-1 shrink-0 text-muted-foreground"
                        onClick={onDismiss}
                    >
                        <X />
                    </Button>
                </div>

                <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <code
                        data-test="api-key-reveal-value"
                        className="min-w-0 flex-1 rounded-2xl border border-white/10 bg-panel-2 px-4 py-3 font-mono text-[15px] break-all select-all"
                    >
                        {apiKey.token}
                    </code>
                    <Button
                        size="lg"
                        data-test="api-key-reveal-copy"
                        onClick={copyKey}
                    >
                        {copied ? <Check /> : <Copy />}
                        {copied ? 'Copied' : 'Copy key'}
                    </Button>
                </div>
            </div>
        </motion.section>
    );
}
