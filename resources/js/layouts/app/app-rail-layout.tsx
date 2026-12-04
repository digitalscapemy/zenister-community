import { usePage } from '@inertiajs/react';
import { AnimatePresence, MotionConfig, motion } from 'motion/react';
import { AccountMenu } from '@/components/zen/account-menu';
import { AppRail } from '@/components/zen/app-rail';
import { Glow } from '@/components/zen/glow';
import { TOP_BAR_SLOT } from '@/components/zen/refresh-button';
import type { Section } from '@/components/zen/screen';
import { NotificationBell } from '@/features/notifications/notification-bell';
import { useIsMobile } from '@/hooks/use-mobile';
import { page } from '@/lib/motion';
import { channels, flows, inbox, insights } from '@/routes';
import { index as connectedApps } from '@/routes/connected-apps';
import type { AppLayoutProps } from '@/types';

const sections: { section: Section; href: () => { url: string } }[] = [
    { section: 'inbox', href: inbox },
    { section: 'insights', href: insights },
    { section: 'flows', href: flows },
    { section: 'channels', href: channels },
    { section: 'agent', href: connectedApps },
];

/** The section a path belongs to; Plan for everything else (composer, settings). */
function sectionOf(path: string): Section {
    const match = sections.find(({ href }) => {
        const url = href().url;

        return path === url || path.startsWith(`${url}/`);
    });

    return match?.section ?? 'plan';
}

/** App frame: glow behind, rail on the left (bottom bar on phones), content animates on page change. */
export default function AppRailLayout({ children }: AppLayoutProps) {
    const { url, component, props } = usePage();
    const isMobile = useIsMobile();
    // Settings screens share one key so their persistent tabs (SettingsTabsLayout)
    // stay mounted: switching tabs swaps only the content, not the whole page.
    // The composer is keyed by the post it opened with, not by its address: the
    // first autosave moves a new draft to its own address (router.replace), and
    // a key on the address would remount the composer and lose what was typed.
    const screen =
        component.startsWith('settings/') || component.startsWith('teams/')
            ? 'settings'
            : component === 'posts/composer'
              ? `composer:${typeof props.postId === 'string' ? props.postId : 'new'}`
              : url.split('?')[0];

    return (
        <MotionConfig reducedMotion="user">
            <Glow section={sectionOf(url.split('?')[0])} />
            <div className="relative z-10 flex h-dvh flex-col-reverse md:flex-row">
                <AppRail />
                {/* layoutScroll: layout animations inside stay right while this scrolls. */}
                <motion.main
                    layoutScroll
                    className="relative min-w-0 flex-1 overflow-x-clip overflow-y-auto"
                >
                    {/* Phones: bell and account at the top right, in line with the screen
                        title, with room on their left for a screen's own icon (refresh).
                        Not over the composer and Batch, which have their own bar. */}
                    {isMobile && !component.startsWith('posts/') && (
                        <div className="absolute top-7 right-4 z-20 flex items-center gap-2 sm:right-6">
                            <div
                                id={TOP_BAR_SLOT}
                                className="flex items-center gap-2 empty:hidden"
                            />
                            <NotificationBell />
                            <AccountMenu />
                        </div>
                    )}
                    <AnimatePresence mode="wait" initial={false}>
                        <motion.div
                            key={screen}
                            variants={page}
                            initial="hidden"
                            animate="show"
                            exit="exit"
                            className="h-full"
                        >
                            {children}
                        </motion.div>
                    </AnimatePresence>
                </motion.main>
            </div>
        </MotionConfig>
    );
}
