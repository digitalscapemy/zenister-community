import { motion } from 'motion/react';
import type { CSSProperties } from 'react';
import type { Section } from '@/components/zen/screen';

type Props = {
    /** Inside the app: one glow in the bottom-right corner, in this section's colour. */
    section?: Section;
};

/** The glow behind the content. Decorative only. */
export function Glow({ section }: Props) {
    if (section) {
        return (
            <motion.div
                aria-hidden
                data-test="glow"
                data-section={section}
                // Larger than the viewport so its edges never drift into view. Sized on the
                // large viewport (lvh) so it does not resize, and jitter, when a
                // phone's address bar slides away during scroll.
                className="pointer-events-none fixed -inset-x-[8%] -top-[8lvh] z-0 h-[116lvh] will-change-transform"
                style={
                    {
                        '--glow': `var(--color-${section})`,
                        transition: '--glow 700ms ease-out',
                        background:
                            'radial-gradient(760px 560px at 92% 92%, color-mix(in srgb, var(--glow) 6%, transparent), transparent 70%),' +
                            'radial-gradient(420px 320px at 96% 70%, color-mix(in srgb, var(--glow) 2.5%, transparent), transparent 72%)',
                    } as CSSProperties
                }
                animate={{
                    x: ['3%', '-5%', '1%'],
                    y: ['3%', '-4%', '-1%'],
                    scale: [1, 1.22, 1.08],
                    opacity: [0.85, 1, 0.9],
                }}
                transition={{
                    duration: 14,
                    ease: 'easeInOut',
                    repeat: Infinity,
                    repeatType: 'mirror',
                }}
            />
        );
    }

    return (
        <motion.div
            aria-hidden
            // Larger than the viewport so its edges never drift into view. Sized on the
            // large viewport (lvh) so it does not resize, and jitter, when a
            // phone's address bar slides away during scroll.
            className="pointer-events-none fixed -inset-x-[8%] -top-[8lvh] z-0 h-[116lvh] will-change-transform"
            style={{
                background:
                    'radial-gradient(520px 380px at 22% -4%, rgb(255 122 69 / 0.34), transparent 70%),' +
                    'radial-gradient(560px 420px at 78% 2%, rgb(255 77 157 / 0.26), transparent 70%),' +
                    'radial-gradient(620px 460px at 58% 34%, rgb(160 125 255 / 0.16), transparent 72%)',
            }}
            animate={{ x: ['-2%', '3%'], y: ['-1%', '2%'], scale: [1, 1.12] }}
            transition={{
                duration: 22,
                ease: 'easeInOut',
                repeat: Infinity,
                repeatType: 'mirror',
            }}
        />
    );
}
