import { motion } from 'motion/react';
import type { CSSProperties, ReactNode } from 'react';
import { stagger } from '@/lib/motion';

export type Section =
    | 'plan'
    | 'inbox'
    | 'insights'
    | 'flows'
    | 'channels'
    | 'agent';

type Props = {
    section: Section;
    children: ReactNode;
};

/** Wrapper for every screen: max width, section colour (`--c`) and staggered entrance. */
export function Screen({ section, children }: Props) {
    return (
        <motion.div
            variants={stagger}
            initial="hidden"
            animate="show"
            style={{ '--c': `var(--color-${section})` } as CSSProperties}
            className="mx-auto flex w-full max-w-[1440px] flex-col gap-8 px-4 pt-8 pb-16 sm:px-6 xl:px-12 2xl:px-16"
        >
            {children}
        </motion.div>
    );
}
