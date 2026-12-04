import { motion } from 'motion/react';
import type { ReactNode } from 'react';
import { fadeUp } from '@/lib/motion';

type Props = {
    /** Plain text before the coloured words. */
    lead: string;
    /** The word or phrase shown in the section colour. */
    accent: string;
    /** Content to the right of the title (buttons, counts). */
    children?: ReactNode;
};

/** Screen title: big, bold, with one phrase in the section colour (`--c`). */
export function PageTitle({ lead, accent, children }: Props) {
    return (
        <motion.div
            variants={fadeUp}
            className="flex flex-col gap-x-6 gap-y-3 sm:flex-row sm:items-center"
        >
            <h1 className="min-w-0 flex-1 pr-36 font-display text-[clamp(1.9rem,4vw,2.6rem)] leading-[1.05] font-extrabold tracking-[-0.03em] text-balance md:pr-0">
                {lead} <span className="text-(--c)">{accent}</span>
            </h1>
            {children && (
                <div className="flex shrink-0 flex-wrap items-center gap-3 sm:ml-auto">
                    {children}
                </div>
            )}
        </motion.div>
    );
}
