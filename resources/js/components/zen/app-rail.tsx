import { Link, usePage } from '@inertiajs/react';
import {
    BarChart3,
    Bot,
    CalendarDays,
    Gem,
    Inbox as InboxIcon,
    Share2,
    Zap,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import AppLogoIcon from '@/components/app-logo-icon';
import { AccountMenu } from '@/components/zen/account-menu';
import type { Section } from '@/components/zen/screen';
import { useInboxUnread } from '@/features/inbox/unread-store';
import { NotificationBell } from '@/features/notifications/notification-bell';
import { useCan } from '@/hooks/use-can';
import { useIsMobile } from '@/hooks/use-mobile';
import { spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { channels, flows, inbox, insights, plan } from '@/routes';
import { show as billing } from '@/routes/billing';
import { index as connectedApps } from '@/routes/connected-apps';

type Item = {
    section: Section;
    label: string;
    icon: LucideIcon;
    href: () => { url: string };
    /** Left out of the phone bottom bar, which has no room for it. */
    desktopOnly?: boolean;
};

const items: Item[] = [
    { section: 'plan', label: 'Plan', icon: CalendarDays, href: plan },
    { section: 'inbox', label: 'Inbox', icon: InboxIcon, href: inbox },
    { section: 'insights', label: 'Insights', icon: BarChart3, href: insights },
    { section: 'flows', label: 'Flows', icon: Zap, href: flows },
    { section: 'channels', label: 'Channels', icon: Share2, href: channels },
    // Connecting an AI agent (the MCP server) lives on the Connected apps screen.
    {
        section: 'agent',
        label: 'AI Agent',
        icon: Bot,
        href: connectedApps,
    },
];

/** Sections with their own colour of the mascot (`public/logo-{section}.webp`). Plan keeps the orange one. */
const tintedLogos: Section[] = [
    'inbox',
    'insights',
    'flows',
    'channels',
    'agent',
];

/** Navigation rail: five sections and the AI agent link, each with its own colour, then the notification bell and the workspace and account menu. On phones it becomes a bottom bar led by the mascot, and the bell and account menu move to the top right. */
export function AppRail() {
    const { currentTeam, inboxUnread } = usePage().props;
    const path = usePage().url.split('?')[0];
    const team = currentTeam?.slug;
    // Null when the plan has no inbox (or the role cannot see it): then there is no badge.
    const unread = useInboxUnread(team, inboxUnread);
    const can = useCan();
    const isMobile = useIsMobile();
    const onBilling = team ? path.startsWith(billing(team).url) : false;
    // The section on screen; Plan (the orange mascot) for everything else.
    const current: Section =
        (team &&
            items.find(({ href }) => {
                const url = href().url;

                return path === url || path.startsWith(`${url}/`);
            })?.section) ||
        'plan';

    return (
        <nav
            aria-label="Main"
            className="relative z-10 flex shrink-0 items-center justify-around gap-0.5 border-t border-white/10 bg-panel px-1.5 py-1.5 md:w-[90px] md:flex-col md:justify-start md:gap-1.5 md:border-t-0 md:bg-transparent md:px-0 md:py-3.5"
        >
            <Link
                href={team ? plan() : '/'}
                aria-label="Zenister"
                className="-my-4 block shrink-0 -translate-y-2 rounded-xl px-0.5 outline-none focus-visible:ring-2 focus-visible:ring-foreground md:my-0 md:mb-3 md:translate-y-0 md:px-0"
            >
                {/* Bigger on phones, rising a little above the bar (negative margins
                    keep the bar's height). The mascot takes the colour of the section on screen: each
                    colour sits over the orange one and fades in or out. */}
                <span className="relative block size-14 md:size-10">
                    <AppLogoIcon className="size-14 md:size-10" />
                    {tintedLogos.map((section) => (
                        <motion.img
                            key={section}
                            src={`/logo-${section}.webp`}
                            alt=""
                            aria-hidden="true"
                            width={128}
                            height={128}
                            draggable={false}
                            data-test={`rail-logo-${section}`}
                            className="absolute inset-0 size-14 md:size-10"
                            initial={false}
                            animate={{ opacity: current === section ? 1 : 0 }}
                            transition={{
                                duration: 0.9,
                                ease: [0.4, 0, 0.2, 1],
                            }}
                        />
                    ))}
                </span>
            </Link>

            {team &&
                items.map(
                    ({ section, label, icon: Icon, href, desktopOnly }) => {
                        const url = href().url;
                        const active =
                            path === url || path.startsWith(`${url}/`);
                        const badge =
                            section === 'inbox' && unread !== null && unread > 0
                                ? unread
                                : null;

                        return (
                            <Link
                                key={section}
                                href={url}
                                prefetch
                                aria-current={active ? 'page' : undefined}
                                className={cn(
                                    'group min-w-0 flex-1 flex-col items-center gap-1 py-1.5 text-[10px] font-medium whitespace-nowrap transition-colors md:w-[80px] md:flex-none md:gap-1.5 md:text-xs',
                                    desktopOnly ? 'hidden md:flex' : 'flex',
                                    active
                                        ? 'text-foreground'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                <span className="relative grid h-[34px] w-[38px] place-items-center transition-transform group-hover:-translate-y-0.5 md:h-10 md:w-11">
                                    {active && (
                                        <motion.span
                                            layoutId="rail-active"
                                            transition={spring}
                                            className="absolute inset-0 rounded-[11px] md:rounded-[13px]"
                                            style={{
                                                background: `var(--color-${section})`,
                                            }}
                                        />
                                    )}
                                    <Icon
                                        className={cn(
                                            'relative size-5 md:size-[22px]',
                                            active && 'text-[#111]',
                                        )}
                                        strokeWidth={1.8}
                                    />
                                    <AnimatePresence>
                                        {badge !== null && (
                                            <motion.span
                                                key="unread"
                                                data-test="rail-inbox-unread"
                                                initial={{
                                                    scale: 0,
                                                    opacity: 0,
                                                }}
                                                animate={{
                                                    scale: 1,
                                                    opacity: 1,
                                                }}
                                                exit={{ scale: 0, opacity: 0 }}
                                                transition={spring}
                                                className={cn(
                                                    'absolute -top-1.5 -right-2 grid h-[18px] min-w-[18px] place-items-center rounded-full px-1 font-mono text-[10px] leading-none font-bold ring-2 ring-background',
                                                    // On the Inbox screen the tile is already the inbox colour.
                                                    active
                                                        ? 'bg-foreground text-background'
                                                        : 'bg-inbox text-[#111]',
                                                )}
                                            >
                                                <span aria-hidden>
                                                    {badge > 99 ? '99+' : badge}
                                                </span>
                                            </motion.span>
                                        )}
                                    </AnimatePresence>
                                </span>
                                {label}
                                {badge !== null && (
                                    <span className="sr-only">
                                        , {badge} unread
                                    </span>
                                )}
                            </Link>
                        );
                    },
                )}

            <div className="hidden flex-1 md:block" />

            {/* On phones these two sit at the top right of the screen instead (AppRailLayout). */}
            {!isMobile && <NotificationBell />}

            {team && can('billing:view') && (
                <Link
                    href={billing(team).url}
                    prefetch
                    data-test="rail-billing"
                    aria-label="Plan & billing"
                    title="Plan & billing"
                    aria-current={onBilling ? 'page' : undefined}
                    className={cn(
                        'group relative hidden size-11 shrink-0 place-items-center rounded-xl transition-colors outline-none hover:text-plan focus-visible:ring-2 focus-visible:ring-foreground md:mb-1.5 md:grid',
                        onBilling
                            ? 'bg-white/10 text-plan'
                            : 'text-muted-foreground',
                    )}
                >
                    <Gem
                        className="size-5 transition-transform group-hover:-translate-y-0.5"
                        strokeWidth={1.8}
                    />
                </Link>
            )}

            {!isMobile && <AccountMenu />}
        </nav>
    );
}
