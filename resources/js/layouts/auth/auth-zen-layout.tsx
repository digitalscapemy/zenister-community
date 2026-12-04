import { Link, usePage } from '@inertiajs/react';
import { MotionConfig, motion } from 'motion/react';
import AppLogo from '@/components/app-logo';
import { Glow } from '@/components/zen/glow';
import { Panel } from '@/components/zen/panel';
import { fadeUp, fadeUpStagger, stagger } from '@/lib/motion';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

const sections = [
    { label: 'Plan', color: 'var(--color-plan)' },
    { label: 'Inbox', color: 'var(--color-inbox)' },
    { label: 'Insights', color: 'var(--color-insights)' },
    { label: 'Flows', color: 'var(--color-flows)' },
    { label: 'Channels', color: 'var(--color-channels)' },
];

/**
 * Frame for every auth page: sunset glow, a big display headline with one
 * coloured phrase, and a translucent panel that holds the form.
 * The headline sits beside the panel on desktop and above it on phones.
 */
export default function AuthZenLayout({
    children,
    title,
    accent,
    description,
}: AuthLayoutProps) {
    const path = usePage().url.split('?')[0];

    return (
        <MotionConfig reducedMotion="user">
            <Glow />
            <div className="relative z-10 flex min-h-svh flex-col overflow-x-clip">
                <header className="mx-auto w-full max-w-[1120px] px-4 pt-5 sm:px-6 sm:pt-7">
                    <Link
                        href={home()}
                        aria-label="Zenister home"
                        className="inline-flex rounded-xl outline-none focus-visible:ring-2 focus-visible:ring-foreground focus-visible:ring-offset-4 focus-visible:ring-offset-background"
                    >
                        <AppLogo />
                    </Link>
                </header>

                <motion.main
                    key={path}
                    variants={stagger}
                    initial="hidden"
                    animate="show"
                    className="mx-auto grid w-full max-w-[1120px] flex-1 content-start items-center gap-7 px-4 pt-8 pb-12 sm:px-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,460px)] lg:content-center lg:gap-16 lg:py-12"
                >
                    <div className="flex flex-col gap-4 lg:gap-6">
                        <motion.h1
                            variants={fadeUp}
                            className="font-display text-[clamp(2.5rem,7.2vw,4.75rem)] leading-[0.96] font-extrabold tracking-[-0.035em] text-balance"
                        >
                            {title}
                            {accent && (
                                <>
                                    {' '}
                                    <span className="text-primary">
                                        {accent}
                                    </span>
                                </>
                            )}
                        </motion.h1>
                        {description && (
                            <motion.p
                                variants={fadeUp}
                                className="max-w-[44ch] text-base text-pretty text-muted-foreground sm:text-lg"
                            >
                                {description}
                            </motion.p>
                        )}
                        <motion.ul
                            variants={fadeUp}
                            aria-hidden
                            className="mt-2 hidden flex-wrap gap-2 lg:flex"
                        >
                            {sections.map(({ label, color }) => (
                                <li
                                    key={label}
                                    className="flex items-center gap-2 rounded-full border border-white/10 bg-panel/70 px-3.5 py-2 text-sm font-medium backdrop-blur-xl"
                                >
                                    <span
                                        className="size-2.5 rounded-full"
                                        style={{ background: color }}
                                    />
                                    {label}
                                </li>
                            ))}
                        </motion.ul>
                    </div>

                    <div className="relative">
                        <motion.div
                            aria-hidden
                            className="pointer-events-none absolute -inset-x-4 -top-10 h-64 rounded-full opacity-30 blur-3xl"
                            style={{
                                background:
                                    'linear-gradient(120deg, #ffb347, #ff7a45 35%, #ff4d9d 70%, #a07dff)',
                            }}
                            animate={{
                                opacity: [0.22, 0.36],
                                scale: [1, 1.08],
                            }}
                            transition={{
                                duration: 9,
                                ease: 'easeInOut',
                                repeat: Infinity,
                                repeatType: 'mirror',
                            }}
                        />
                        <Panel
                            variants={fadeUpStagger}
                            className="relative flex flex-col gap-5 rounded-[22px] p-5 sm:p-8"
                        >
                            {children}
                        </Panel>
                    </div>
                </motion.main>
            </div>
        </MotionConfig>
    );
}
