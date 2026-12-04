import { Head, Link, usePage } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import { motion } from 'motion/react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/zen/empty-state';
import { PageTitle } from '@/components/zen/page-title';
import { RefreshButton } from '@/components/zen/refresh-button';
import { PlatformIcon } from '@/components/zen/platform-icon';
import { Screen } from '@/components/zen/screen';
import { ConversationPane } from '@/features/inbox/conversation';
import { longAgo } from '@/features/inbox/format';
import type { ReplyMode } from '@/features/inbox/reply-box';
import { ThreadList } from '@/features/inbox/thread-list';
import type { InboxPageProps } from '@/features/inbox/types';
import { useInbox } from '@/features/inbox/use-inbox';
import { useCan } from '@/hooks/use-can';
import { fadeUp } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { channels as channelsRoute } from '@/routes';

const pill =
    'inline-flex rounded-full bg-(--c) px-4 py-2 text-sm font-semibold text-[#111] transition-transform hover:scale-[1.03] active:scale-95';

/** True while the person is typing somewhere: single-key shortcuts stay out of the way. */
function typing(target: EventTarget | null): boolean {
    return (
        target instanceof HTMLElement &&
        (target.isContentEditable ||
            ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))
    );
}

export default function Inbox(props: InboxPageProps) {
    const { currentTeam } = usePage().props;
    const workspace = currentTeam?.slug ?? '';

    return (
        <>
            <Head title="Inbox" />
            <Screen section="inbox">
                {props.locked ? (
                    <>
                        <PageTitle
                            lead="Every conversation,"
                            accent="one place"
                        />
                        <EmptyState
                            title="The inbox is not part of your plan"
                            action={
                                props.upgradeUrl && (
                                    <a
                                        href={props.upgradeUrl}
                                        data-test="inbox-see-plans"
                                        className={pill}
                                    >
                                        See plans
                                    </a>
                                )
                            }
                        >
                            Comments, direct messages, reviews and mentions from
                            every channel in one list, answered as a team.
                            Upgrade the workspace's plan to switch it on.
                        </EmptyState>
                    </>
                ) : (
                    <InboxScreen {...props} workspace={workspace} />
                )}
            </Screen>
        </>
    );
}

function InboxScreen({
    workspace,
    channels = [],
    platforms = [],
    members = [],
    me = 0,
    initialThread = null,
}: InboxPageProps & { workspace: string }) {
    const can = useCan();
    const inbox = useInbox(workspace, initialThread);
    const [mode, setMode] = useState<ReplyMode>(
        can('inbox:reply') ? 'reply' : 'note',
    );
    const searchRef = useRef<HTMLInputElement>(null);
    const replyRef = useRef<HTMLTextAreaElement>(null);

    const withInbox = channels.filter((channel) => channel.inbox !== 'none');
    const ready = channels.filter((channel) => channel.inbox === 'ready');
    const reconnect = channels.filter(
        (channel) => channel.inbox === 'reconnect',
    );

    const permissions = {
        reply: can('inbox:reply'),
        note: can('inbox:note'),
        assignAny: can('inbox:assign'),
        assignSelf: can('inbox:assign-self'),
        manageSaved: can('saved-reply:manage'),
    };

    const { list, selected, select, conversation, update } = inbox;
    const canChange = permissions.assignAny || permissions.assignSelf;
    const thread = conversation?.thread ?? null;

    // The keyboard: J and K walk the list, R and N write, E is done, A is mine, X ticks, / searches.
    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            if (
                event.metaKey ||
                event.ctrlKey ||
                event.altKey ||
                typing(event.target) ||
                document.querySelector('[role="dialog"], [role="menu"]')
            ) {
                return;
            }

            const key = event.key.toLowerCase();
            const threads = list.threads ?? [];

            if (key === 'j' || key === 'k') {
                const at = threads.findIndex((row) => row.id === selected);
                const next =
                    threads[
                        key === 'j'
                            ? Math.min(threads.length - 1, at + 1)
                            : Math.max(0, at - 1)
                    ];

                if (next) {
                    event.preventDefault();
                    select(next.id);
                    document
                        .querySelector(`[data-thread="${next.id}"]`)
                        ?.scrollIntoView({ block: 'nearest' });
                }
            } else if (key === '/') {
                event.preventDefault();
                searchRef.current?.focus();
            } else if (key === 'escape' && selected) {
                select(null);
            } else if (thread && (key === 'r' || key === 'n')) {
                const wanted = key === 'r' ? 'reply' : 'note';

                if (wanted === 'reply' ? permissions.reply : permissions.note) {
                    event.preventDefault();
                    setMode(wanted);
                    window.setTimeout(() => replyRef.current?.focus(), 0);
                }
            } else if (key === 'x' && selected && canChange) {
                event.preventDefault();
                inbox.togglePicked(selected);
            } else if (thread && key === 'e') {
                event.preventDefault();
                void update(thread.id, {
                    status: thread.status === 'open' ? 'done' : 'open',
                });
            } else if (thread && key === 'a' && thread.assignee?.id !== me) {
                event.preventDefault();
                void update(thread.id, { assignee_id: me });
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    });

    const title = (
        <PageTitle lead="Every conversation," accent="one place">
            {ready.length > 0 && (
                <>
                    <span
                        data-test="inbox-checked"
                        className="font-mono text-xs text-muted-foreground"
                    >
                        {list.checkedAt
                            ? `Checked ${longAgo(list.checkedAt)}`
                            : 'Not checked yet'}
                    </span>
                    <RefreshButton
                        onClick={() => void inbox.refresh()}
                        busy={inbox.refreshing}
                        label="Refresh"
                        data-test="inbox-refresh"
                    />
                </>
            )}
        </PageTitle>
    );

    const warnings = reconnect.length > 0 && (
        <motion.ul variants={fadeUp} className="grid gap-2">
            {reconnect.map((channel) => (
                <li
                    key={channel.id}
                    data-test="inbox-reconnect"
                    className="flex flex-wrap items-center gap-3 rounded-2xl border border-warn/40 bg-warn/8 px-4 py-3 text-[15px]"
                >
                    <TriangleAlert
                        aria-hidden
                        className="size-5 shrink-0 text-warn"
                    />
                    <PlatformIcon platform={channel.platform} size="sm" />
                    <span className="min-w-0 flex-1">
                        <strong className="font-semibold">
                            {channel.name}
                        </strong>{' '}
                        has to be reconnected before its messages arrive here.
                    </span>
                    {can('channel:connect') && workspace && (
                        <Button asChild size="sm" variant="secondary">
                            <Link href={channelsRoute().url}>
                                Reconnect
                            </Link>
                        </Button>
                    )}
                </li>
            ))}
        </motion.ul>
    );

    // No channel that could have an inbox: say which platforms do.
    if (withInbox.length === 0) {
        return (
            <>
                {title}
                <EmptyState
                    title="No channel with an inbox yet"
                    action={
                        workspace && (
                            <Link
                                href={channelsRoute().url}
                                className={pill}
                            >
                                Connect a channel
                            </Link>
                        )
                    }
                >
                    {platforms.length > 0
                        ? `Comments, messages, reviews and mentions land here once you connect one of these: ${platforms.map((platform) => platform.name).join(', ')}.`
                        : 'Comments, messages, reviews and mentions land here once a channel with an inbox is connected. None is switched on for this workspace yet.'}
                </EmptyState>
            </>
        );
    }

    return (
        <>
            {title}
            {warnings}
            <motion.div
                variants={fadeUp}
                className="grid h-[calc(100dvh-14rem)] min-h-[36rem] gap-4 lg:grid-cols-[22.5rem_minmax(0,1fr)]"
            >
                <ThreadList
                    inbox={inbox}
                    channels={ready}
                    members={members}
                    me={me}
                    can={permissions}
                    searchRef={searchRef}
                    className={cn(selected !== null && 'hidden lg:flex')}
                />
                <ConversationPane
                    workspace={workspace}
                    inbox={inbox}
                    members={members}
                    me={me}
                    can={permissions}
                    mode={mode}
                    onMode={setMode}
                    replyRef={replyRef}
                    onBack={() => select(null)}
                    className={cn(selected === null && 'hidden lg:flex')}
                />
            </motion.div>
        </>
    );
}
