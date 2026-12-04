import { Link, router, usePage } from '@inertiajs/react';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import {
    Bell,
    BellOff,
    CheckCheck,
    CircleAlert,
    CirclePause,
    CreditCard,
    Gauge,
    ListChecks,
    MessageSquareWarning,
    Unplug,
    UserRoundCheck,
    Webhook,
    X,
    Zap,
    ZapOff,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useState } from 'react';
import type { MouseEvent } from 'react';
import { Spinner } from '@/components/ui/spinner';
import { longAgo } from '@/features/inbox/format';
import { errorMessage, isAbort } from '@/features/posts/api';
import { useIsMobile } from '@/hooks/use-mobile';
import { ease, fadeUp, spring, stagger } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { edit as notificationSettings } from '@/routes/notification-preferences';
import {
    listNotifications,
    markAllNotificationsRead,
    markNotificationRead,
} from './api';
import type { NotificationItem } from './types';
import {
    setLiveNotificationsUnread,
    useNotificationsUnread,
} from './unread-store';

/** How a kind looks in the panel: its icon, and the colour of the tile behind it. */
const looks: Record<string, { icon: LucideIcon; tone: string }> = {
    post_failed: { icon: CircleAlert, tone: 'bg-bad/15 text-bad' },
    post_held: { icon: CirclePause, tone: 'bg-warn/15 text-warn' },
    after_publish_failed: {
        icon: MessageSquareWarning,
        tone: 'bg-bad/15 text-bad',
    },
    batch_finished: { icon: ListChecks, tone: 'bg-ok/15 text-ok' },
    channel_reconnect: { icon: Unplug, tone: 'bg-warn/15 text-warn' },
    flow_paused: { icon: ZapOff, tone: 'bg-warn/15 text-warn' },
    flow_reassigned: {
        icon: UserRoundCheck,
        tone: 'bg-flows/15 text-flows',
    },
    flow_message: { icon: Zap, tone: 'bg-flows/15 text-flows' },
    webhook_failing: { icon: Webhook, tone: 'bg-warn/15 text-warn' },
    webhook_disabled: { icon: Webhook, tone: 'bg-bad/15 text-bad' },
    usage_limit_near: { icon: Gauge, tone: 'bg-warn/15 text-warn' },
    billing_payment_failed: { icon: CreditCard, tone: 'bg-bad/15 text-bad' },
    billing_subscription_cancelled: {
        icon: CreditCard,
        tone: 'bg-warn/15 text-warn',
    },
    billing_trial_ending: { icon: CreditCard, tone: 'bg-warn/15 text-warn' },
};

const fallbackLook = { icon: Bell, tone: 'bg-white/10 text-foreground' };

/**
 * The bell on the navigation rail, with the number of unread notifications,
 * and the panel it opens: everything the signed-in person was told, newest
 * first, across all their workspaces.
 */
export function NotificationBell() {
    const { notificationsUnread } = usePage().props;
    const fromServer = notificationsUnread ?? 0;
    const unread = useNotificationsUnread(fromServer);
    const [open, setOpen] = useState(false);
    const isMobile = useIsMobile();

    return (
        <DialogPrimitive.Root open={open} onOpenChange={setOpen}>
            <DialogPrimitive.Trigger asChild>
                <button
                    type="button"
                    data-test="rail-notifications"
                    aria-label={
                        unread > 0
                            ? `Notifications, ${unread} unread`
                            : 'Notifications'
                    }
                    className={cn(
                        'group relative grid size-10 shrink-0 place-items-center rounded-xl text-muted-foreground transition-colors outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground md:mb-1.5 md:size-11',
                        open && 'bg-white/10 text-foreground',
                    )}
                >
                    <Bell
                        className="size-5 transition-transform group-hover:-rotate-12"
                        strokeWidth={1.8}
                    />
                    <AnimatePresence>
                        {unread > 0 && (
                            <motion.span
                                key="unread"
                                aria-hidden
                                data-test="rail-notifications-unread"
                                initial={{ scale: 0, opacity: 0 }}
                                animate={{ scale: 1, opacity: 1 }}
                                exit={{ scale: 0, opacity: 0 }}
                                transition={spring}
                                className="absolute -top-0.5 -right-0.5 grid h-[18px] min-w-[18px] place-items-center rounded-full bg-plan px-1 font-mono text-[10px] leading-none font-bold text-[#111] ring-2 ring-background"
                            >
                                {unread > 99 ? '99+' : unread}
                            </motion.span>
                        )}
                    </AnimatePresence>
                </button>
            </DialogPrimitive.Trigger>

            <AnimatePresence>
                {open && (
                    <DialogPrimitive.Portal forceMount>
                        <DialogPrimitive.Overlay asChild forceMount>
                            <motion.div
                                initial={{ opacity: 0 }}
                                animate={{ opacity: 1 }}
                                exit={{ opacity: 0 }}
                                transition={ease}
                                className="fixed inset-0 z-50 bg-black/55 backdrop-blur-[2px]"
                            />
                        </DialogPrimitive.Overlay>
                        <DialogPrimitive.Content
                            asChild
                            forceMount
                            aria-describedby={undefined}
                        >
                            <motion.div
                                data-test="notification-panel"
                                initial={
                                    isMobile
                                        ? { opacity: 0, y: 28 }
                                        : { opacity: 0, x: -14 }
                                }
                                animate={{ opacity: 1, x: 0, y: 0 }}
                                exit={
                                    isMobile
                                        ? { opacity: 0, y: 28 }
                                        : { opacity: 0, x: -14 }
                                }
                                transition={ease}
                                className="fixed inset-x-0 bottom-0 z-50 flex max-h-[85dvh] flex-col overflow-hidden rounded-t-[24px] border border-white/10 bg-panel shadow-2xl outline-none md:inset-x-auto md:top-3 md:bottom-3 md:left-[86px] md:max-h-none md:w-[420px] md:rounded-[22px]"
                            >
                                <NotificationPanel
                                    fromServer={fromServer}
                                    close={() => setOpen(false)}
                                />
                            </motion.div>
                        </DialogPrimitive.Content>
                    </DialogPrimitive.Portal>
                )}
            </AnimatePresence>
        </DialogPrimitive.Root>
    );
}

type PanelProps = {
    /** The unread count the page came with: what the panel's own count replaces on the bell. */
    fromServer: number;
    close: () => void;
};

function NotificationPanel({ fromServer, close }: PanelProps) {
    const [items, setItems] = useState<NotificationItem[]>([]);
    const [next, setNext] = useState<string | null>(null);
    const [status, setStatus] = useState<'loading' | 'ready' | 'failed'>(
        'loading',
    );
    const [loadingMore, setLoadingMore] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const [attempt, setAttempt] = useState(0);

    // The first page, every time the panel opens (and on "Try again").
    useEffect(() => {
        const controller = new AbortController();

        listNotifications(null, controller.signal)
            .then((page) => {
                setItems(page.data);
                setNext(page.next);
                setStatus('ready');
                setLiveNotificationsUnread(page.unread, fromServer);
            })
            .catch((error: unknown) => {
                if (!isAbort(error)) {
                    setProblem(errorMessage(error));
                    setStatus('failed');
                }
            });

        return () => controller.abort();
    }, [attempt, fromServer]);

    const anyUnread = items.some((item) => !item.read);

    const showMore = async () => {
        if (!next || loadingMore) {
            return;
        }

        setLoadingMore(true);
        setProblem(null);

        try {
            const page = await listNotifications(next);

            setItems((current) => {
                const known = new Set(current.map((item) => item.id));

                return [
                    ...current,
                    ...page.data.filter((item) => !known.has(item.id)),
                ];
            });
            setNext(page.next);
            setLiveNotificationsUnread(page.unread, fromServer);
        } catch (error) {
            setProblem(errorMessage(error));
        } finally {
            setLoadingMore(false);
        }
    };

    const markRead = async (item: NotificationItem) => {
        if (item.read) {
            return;
        }

        setItems((current) =>
            current.map((row) =>
                row.id === item.id ? { ...row, read: true } : row,
            ),
        );

        try {
            const { unread } = await markNotificationRead(item.id);

            setLiveNotificationsUnread(unread, fromServer);
        } catch {
            // Still unread on the server: the next time the panel opens says so.
        }
    };

    const markAll = async () => {
        const before = items;

        setItems((current) => current.map((row) => ({ ...row, read: true })));
        setProblem(null);

        try {
            const { unread } = await markAllNotificationsRead();

            setLiveNotificationsUnread(unread, fromServer);
        } catch (error) {
            setItems(before);
            setProblem(errorMessage(error));
        }
    };

    const open = async (
        event: MouseEvent<HTMLAnchorElement>,
        item: NotificationItem,
    ) => {
        // A new tab or window: the browser opens it, we only mark it read.
        if (
            event.metaKey ||
            event.ctrlKey ||
            event.shiftKey ||
            event.button !== 0
        ) {
            void markRead(item);

            return;
        }

        event.preventDefault();

        await markRead(item);
        close();

        if (item.url) {
            router.visit(item.url);
        }
    };

    return (
        <>
            <div className="flex items-center gap-2 border-b border-white/10 py-3 pr-3 pl-5">
                <DialogPrimitive.Title className="min-w-0 flex-1 font-display text-[22px] leading-tight font-extrabold tracking-[-0.02em]">
                    Notifications
                </DialogPrimitive.Title>
                {anyUnread && (
                    <button
                        type="button"
                        onClick={markAll}
                        data-test="notifications-mark-all"
                        className="flex h-10 shrink-0 items-center gap-1.5 rounded-full px-3 text-sm font-semibold text-muted-foreground transition-colors outline-none hover:bg-white/5 hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                    >
                        <CheckCheck className="size-4" />
                        Mark all read
                    </button>
                )}
                <DialogPrimitive.Close className="grid size-10 shrink-0 place-items-center rounded-full text-muted-foreground transition-colors outline-none hover:bg-white/5 hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground">
                    <X className="size-[18px]" />
                    <span className="sr-only">Close</span>
                </DialogPrimitive.Close>
            </div>

            <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain p-2">
                {status === 'loading' && (
                    <div
                        role="status"
                        className="grid place-items-center py-16 text-muted-foreground"
                    >
                        <Spinner className="size-6" />
                        <span className="sr-only">Loading notifications</span>
                    </div>
                )}

                {status === 'failed' && (
                    <div className="flex flex-col items-start gap-3 p-5">
                        <p className="text-[15px] text-muted-foreground">
                            {problem ??
                                'Your notifications could not be loaded.'}
                        </p>
                        <button
                            type="button"
                            onClick={() => {
                                setStatus('loading');
                                setProblem(null);
                                setAttempt((count) => count + 1);
                            }}
                            className="h-10 rounded-full border border-white/15 px-4 text-sm font-semibold transition-colors outline-none hover:bg-white/5 focus-visible:ring-2 focus-visible:ring-foreground"
                        >
                            Try again
                        </button>
                    </div>
                )}

                {status === 'ready' && items.length === 0 && (
                    <motion.div
                        variants={fadeUp}
                        initial="hidden"
                        animate="show"
                        data-test="notifications-empty"
                        className="flex flex-col items-center gap-3 px-6 py-14 text-center"
                    >
                        <span className="grid size-14 place-items-center rounded-2xl bg-white/5 text-muted-foreground">
                            <BellOff className="size-6" strokeWidth={1.8} />
                        </span>
                        <h3 className="font-display text-xl leading-tight font-extrabold tracking-[-0.02em]">
                            Nothing to tell you yet
                        </h3>
                        <p className="max-w-[34ch] text-[15px] text-pretty text-muted-foreground">
                            When a post does not go out, a channel needs to be
                            reconnected or a flow stops, you will see it here.
                        </p>
                    </motion.div>
                )}

                {status === 'ready' && items.length > 0 && (
                    <motion.ul
                        variants={stagger}
                        initial="hidden"
                        animate="show"
                        className="grid grid-cols-[minmax(0,1fr)] gap-1"
                    >
                        {items.map((item) => (
                            <motion.li key={item.id} variants={fadeUp}>
                                <Row
                                    item={item}
                                    onOpen={open}
                                    onRead={markRead}
                                />
                            </motion.li>
                        ))}
                    </motion.ul>
                )}

                {status === 'ready' && problem && (
                    <p role="alert" className="px-3 pt-3 text-sm text-bad">
                        {problem}
                    </p>
                )}

                {status === 'ready' && next && (
                    <div className="p-2 pt-3">
                        <button
                            type="button"
                            onClick={showMore}
                            disabled={loadingMore}
                            data-test="notifications-more"
                            className="flex h-11 w-full items-center justify-center gap-2 rounded-full border border-white/10 text-sm font-semibold text-muted-foreground transition-colors outline-none hover:bg-white/5 hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground disabled:opacity-60"
                        >
                            {loadingMore && <Spinner className="size-4" />}
                            Show more
                        </button>
                    </div>
                )}
            </div>

            <div className="border-t border-white/10 px-5 py-3">
                <Link
                    href={notificationSettings().url}
                    onClick={close}
                    className="rounded text-sm font-medium text-muted-foreground underline-offset-4 outline-none hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-foreground"
                >
                    Choose what you are told
                </Link>
            </div>
        </>
    );
}

type RowProps = {
    item: NotificationItem;
    onOpen: (
        event: MouseEvent<HTMLAnchorElement>,
        item: NotificationItem,
    ) => void;
    onRead: (item: NotificationItem) => void;
};

function Row({ item, onOpen, onRead }: RowProps) {
    const { icon: Icon, tone } = looks[item.kind] ?? fallbackLook;

    const className = cn(
        'flex w-full gap-3 rounded-2xl p-3 text-left transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
        item.read ? 'hover:bg-white/[0.04]' : 'bg-white/[0.05]',
        (item.url || !item.read) && 'hover:bg-white/[0.08]',
    );

    const content = (
        <>
            <span
                aria-hidden
                className={cn(
                    'grid size-10 shrink-0 place-items-center rounded-xl',
                    tone,
                )}
            >
                <Icon className="size-5" strokeWidth={1.8} />
            </span>
            <span className="flex min-w-0 flex-1 flex-col gap-1">
                <span
                    className={cn(
                        'line-clamp-2 text-[15px] leading-snug font-semibold break-words',
                        item.read && 'text-foreground/75',
                    )}
                >
                    {item.title}
                </span>
                {item.body && (
                    <span className="line-clamp-2 text-sm leading-snug break-words text-muted-foreground">
                        {item.body}
                    </span>
                )}
                <span className="mt-0.5 flex min-w-0 items-center gap-2 text-xs text-muted-foreground">
                    {item.workspace && (
                        <span className="max-w-[60%] truncate rounded-full border border-white/10 px-2 py-0.5 font-medium">
                            {item.workspace.name}
                        </span>
                    )}
                    {item.created_at && (
                        <time dateTime={item.created_at} className="shrink-0">
                            {longAgo(item.created_at)}
                        </time>
                    )}
                </span>
            </span>
            {!item.read && (
                <span className="mt-1.5 size-2.5 shrink-0 rounded-full bg-plan">
                    <span className="sr-only">Unread</span>
                </span>
            )}
        </>
    );

    if (item.url) {
        return (
            <a
                href={item.url}
                onClick={(event) => onOpen(event, item)}
                data-test="notification-item"
                data-read={item.read}
                className={className}
            >
                {content}
            </a>
        );
    }

    // Nothing to open: pressing it only marks it read.
    return (
        <button
            type="button"
            onClick={() => onRead(item)}
            disabled={item.read}
            data-test="notification-item"
            data-read={item.read}
            className={cn(className, 'disabled:cursor-default')}
        >
            {content}
        </button>
    );
}
