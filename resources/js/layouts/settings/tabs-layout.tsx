import { Link, usePage } from '@inertiajs/react';
import { motion } from 'motion/react';
import type { CSSProperties, ReactNode } from 'react';
import { useCan } from '@/hooks/use-can';
import { spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { index as apiKeys } from '@/routes/api-keys';
import { show as billing } from '@/routes/billing';
import { index as connectedApps } from '@/routes/connected-apps';
import { edit as editNotifications } from '@/routes/notification-preferences';
import { edit as editProfile } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import { index as workspaces } from '@/routes/teams';

const tabs = [
    { title: 'Profile', href: editProfile().url },
    { title: 'Security', href: editSecurity().url },
    { title: 'Notifications', href: editNotifications().url },
    { title: 'Workspaces', href: workspaces().url },
    { title: 'Connected apps', href: connectedApps().url },
];

/**
 * The frame and pill tabs of every settings screen. It is a persistent
 * layout (see app.tsx), so moving between tabs swaps only the content below
 * and the active pill slides over instead of the whole frame redrawing.
 */
export default function SettingsTabsLayout({
    children,
}: {
    children: ReactNode;
}) {
    const page = usePage();
    const path = page.url.split('?')[0];
    const can = useCan();
    const { currentTeam } = page.props;

    // Screens of the current workspace, only for who may open them.
    const items = [
        ...tabs,
        ...(currentTeam && can('billing:view')
            ? [{ title: 'Plan & billing', href: billing(currentTeam.slug).url }]
            : []),
        ...(currentTeam && can('api-key:manage')
            ? [{ title: 'API keys', href: apiKeys(currentTeam.slug).url }]
            : []),
    ];

    // The longest address that matches: a workspace's own screens live under /settings/workspaces.
    const current = items
        .filter(({ href }) => path === href || path.startsWith(`${href}/`))
        .sort((a, b) => b.href.length - a.href.length)[0]?.href;

    return (
        <div
            style={{ '--c': 'var(--color-plan)' } as CSSProperties}
            className="mx-auto flex w-full max-w-[1440px] flex-col gap-6 px-4 pt-8 pb-16 sm:px-6 xl:px-12 2xl:px-16"
        >
            <motion.nav
                initial={{ opacity: 0, y: 8 }}
                animate={{ opacity: 1, y: 0 }}
                transition={spring}
                aria-label="Settings"
                // On phones the bell and account sit at the top right: the tabs leave room for them.
                className="grid grid-cols-2 gap-1.5 pr-24 sm:flex sm:flex-wrap md:pr-0"
            >
                {items.map(({ title, href }) => {
                    const active = href === current;

                    return (
                        <Link
                            key={href}
                            href={href}
                            prefetch
                            aria-current={active ? 'page' : undefined}
                            className={cn(
                                'relative flex h-11 min-w-0 items-center justify-center rounded-full px-2 text-[13px] font-semibold whitespace-nowrap transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground sm:px-5 sm:text-[15px]',
                                active
                                    ? 'text-background'
                                    : 'border border-white/10 bg-panel/70 text-muted-foreground backdrop-blur-xl hover:text-foreground',
                            )}
                        >
                            {active && (
                                <motion.span
                                    layoutId="settings-tab"
                                    transition={spring}
                                    className="absolute inset-0 rounded-full bg-foreground"
                                />
                            )}
                            <span className="relative">{title}</span>
                        </Link>
                    );
                })}
            </motion.nav>

            {children}
        </div>
    );
}
