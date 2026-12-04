import { motion } from 'motion/react';
import type { ReactNode } from 'react';
import { PageTitle } from '@/components/zen/page-title';
import { fadeUp, stagger } from '@/lib/motion';

type Props = {
    /** Plain text at the start of the screen title. */
    lead: string;
    /** The word or phrase shown in the accent colour. */
    accent: string;
    /** One line under the title. */
    description?: string;
    /** Buttons to the right of the title. */
    actions?: ReactNode;
    children: ReactNode;
};

/**
 * The content of a settings screen: a big title, then a single column of
 * panels. The frame and the pill tabs around it are SettingsTabsLayout, a
 * persistent layout, so only this part changes from tab to tab.
 */
export default function SettingsLayout({
    lead,
    accent,
    description,
    actions,
    children,
}: Props) {
    return (
        <motion.div
            variants={stagger}
            initial="hidden"
            animate="show"
            className="flex flex-col gap-6"
        >
            <div className="flex flex-wrap items-end justify-between gap-x-6 gap-y-4">
                <div className="flex min-w-0 flex-col gap-3">
                    <PageTitle lead={lead} accent={accent} />
                    {description && (
                        <motion.p
                            variants={fadeUp}
                            className="max-w-[56ch] text-base text-pretty text-muted-foreground sm:text-lg"
                        >
                            {description}
                        </motion.p>
                    )}
                </div>
                {actions && (
                    <motion.div variants={fadeUp}>{actions}</motion.div>
                )}
            </div>

            {children}
        </motion.div>
    );
}
