import { motion } from 'motion/react';
import type { ComponentProps } from 'react';
import { fadeUp } from '@/lib/motion';
import { cn } from '@/lib/utils';

/** Translucent card over the glow. Enters with `fadeUp` inside a `stagger` container. */
export function Panel({
    className,
    ...props
}: ComponentProps<typeof motion.div>) {
    return (
        <motion.div
            variants={fadeUp}
            className={cn(
                'rounded-[20px] border border-white/10 bg-panel/85 backdrop-blur-xl',
                className,
            )}
            {...props}
        />
    );
}
