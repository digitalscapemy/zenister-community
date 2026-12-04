import { Link } from '@inertiajs/react';
import {
    AlarmClock,
    ArrowLeft,
    ArrowUpRight,
    Check,
    ChevronDown,
    CircleAlert,
    EyeOff,
    Heart,
    RotateCcw,
    StickyNote,
    Trash2,
    UserRound,
} from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode, RefObject } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import { ChannelAvatar } from '@/features/posts/post-bits';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { edit as editPost } from '@/routes/posts';
import { Attachments } from './attachments';
import { KindLabel, PersonAvatar, Stars } from './bits';
import { messageTime, personName, snoozeTime } from './format';
import { ReplyBox } from './reply-box';
import { SnoozeMenu } from './snooze-menu';
import type { ReplyMode } from './reply-box';
import type {
    InboxMember,
    InboxMessage,
    InboxThreadDetail,
    MessageAction,
} from './types';
import type { Inbox, ThreadChanges } from './use-inbox';

type Permissions = {
    reply: boolean;
    note: boolean;
    /** Assign anyone, change any status. */
    assignAny: boolean;
    /** Take a free conversation, work on your own. */
    assignSelf: boolean;
    manageSaved: boolean;
};

type Props = {
    workspace: string;
    inbox: Inbox;
    members: InboxMember[];
    me: number;
    can: Permissions;
    mode: ReplyMode;
    onMode: (mode: ReplyMode) => void;
    replyRef: RefObject<HTMLTextAreaElement | null>;
    /** Back to the list, on a narrow screen. */
    onBack: () => void;
    className?: string;
};

const SHORTCUTS: [string, string][] = [
    ['J / K', 'Next and previous conversation'],
    ['R', 'Write a reply'],
    ['N', 'Write an internal note'],
    ['E', 'Mark done, or open again'],
    ['A', 'Assign to me'],
    ['X', 'Select for a bulk action'],
    ['/', 'Search'],
];

/** The right side of the Inbox: one conversation, and the box to answer it. */
export function ConversationPane({
    workspace,
    inbox,
    members,
    me,
    can,
    mode,
    onMode,
    replyRef,
    onBack,
    className,
}: Props) {
    const { conversation, selected } = inbox;
    const thread = conversation?.thread ?? null;
    const shell = cn(
        'flex min-h-0 flex-col overflow-hidden rounded-[20px] border border-white/10 bg-panel/85 backdrop-blur-xl',
        className,
    );

    if (selected === null) {
        return (
            <section aria-label="Conversation" className={shell}>
                <div className="m-auto grid max-w-sm gap-4 p-8">
                    <h2 className="font-display text-2xl leading-tight font-extrabold tracking-[-0.02em]">
                        Pick a conversation
                    </h2>
                    <p className="text-[15px] text-muted-foreground">
                        Or stay on the keyboard:
                    </p>
                    <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
                        {SHORTCUTS.map(([keys, what]) => (
                            <div key={keys} className="contents">
                                <dt>
                                    <kbd className="rounded-md border border-white/15 bg-panel-2 px-2 py-0.5 font-mono text-xs">
                                        {keys}
                                    </kbd>
                                </dt>
                                <dd className="text-muted-foreground">
                                    {what}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </div>
            </section>
        );
    }

    if (conversation === null || (thread === null && !conversation.error)) {
        return (
            <section aria-label="Conversation" className={shell}>
                <div className="m-auto grid place-items-center gap-3 p-8">
                    <Spinner className="size-6 text-muted-foreground" />
                    <span className="sr-only">Loading the conversation</span>
                </div>
            </section>
        );
    }

    if (thread === null) {
        return (
            <section aria-label="Conversation" className={shell}>
                <div className="m-auto grid justify-items-start gap-3 p-8">
                    <p role="alert" className="text-[15px] text-bad">
                        {conversation.error}
                    </p>
                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        onClick={onBack}
                    >
                        Back to the list
                    </Button>
                </div>
            </section>
        );
    }

    const mine = thread.assignee?.id === me;
    const canStatus = can.assignAny || (can.assignSelf && mine);

    return (
        <section
            aria-label={`Conversation with ${personName(thread.participant)}`}
            data-test="inbox-conversation"
            className={shell}
        >
            <Header
                thread={thread}
                members={members}
                me={me}
                can={can}
                canStatus={canStatus}
                participantThreads={conversation.participantThreads}
                onBack={onBack}
                onUpdate={(changes) => inbox.update(thread.id, changes)}
            />

            <Messages
                key={thread.id}
                workspace={workspace}
                thread={thread}
                messages={conversation.messages}
                canAct={can.reply}
                onRetry={(id) => void inbox.retry(thread.id, id)}
                onAct={(id, action) => void inbox.act(thread.id, id, action)}
            />

            <ReplyBox
                key={`reply-${thread.id}`}
                workspace={workspace}
                thread={thread}
                mode={mode}
                onMode={onMode}
                inputRef={replyRef}
                canReply={can.reply}
                canNote={can.note}
                canManageSaved={can.manageSaved}
                onReply={(text, options) =>
                    inbox.reply(thread.id, text, options)
                }
                onNote={(text) => inbox.note(thread.id, text)}
            />
        </section>
    );
}

function Header({
    thread,
    members,
    me,
    can,
    canStatus,
    participantThreads,
    onBack,
    onUpdate,
}: {
    thread: InboxThreadDetail;
    members: InboxMember[];
    me: number;
    can: Permissions;
    canStatus: boolean;
    participantThreads: number;
    onBack: () => void;
    onUpdate: (changes: ThreadChanges) => Promise<boolean>;
}) {
    const name = personName(thread.participant);
    const mine = thread.assignee?.id === me;
    const canAssign =
        can.assignAny || (can.assignSelf && (thread.assignee === null || mine));

    return (
        <header className="grid gap-3 border-b border-white/10 p-4">
            <div className="flex items-start gap-3">
                <Button
                    type="button"
                    size="icon"
                    variant="ghost"
                    aria-label="Back to conversations"
                    onClick={onBack}
                    className="-ml-2 lg:hidden"
                >
                    <ArrowLeft className="size-5" />
                </Button>
                <PersonAvatar
                    name={name}
                    src={thread.participant.avatar_url}
                    size="lg"
                />
                <div className="grid min-w-0 flex-1 gap-0.5">
                    <h2 className="truncate font-display text-xl leading-tight font-extrabold tracking-[-0.02em]">
                        {name}
                    </h2>
                    <p className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-sm text-muted-foreground">
                        <KindLabel kind={thread.kind} />
                        {thread.rating !== null && (
                            <Stars rating={thread.rating} />
                        )}
                        {thread.participant.handle &&
                            thread.participant.handle !== name &&
                            (thread.participant.profile_url ? (
                                <a
                                    href={thread.participant.profile_url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="truncate underline-offset-4 hover:text-foreground hover:underline"
                                >
                                    {thread.participant.handle}
                                </a>
                            ) : (
                                <span className="truncate">
                                    {thread.participant.handle}
                                </span>
                            ))}
                        {participantThreads > 1 && (
                            <span>
                                {participantThreads} conversations with you
                            </span>
                        )}
                    </p>
                </div>
                {thread.external_url && (
                    <Button
                        asChild
                        size="sm"
                        variant="ghost"
                        className="hidden shrink-0 sm:inline-flex"
                    >
                        <a
                            href={thread.external_url}
                            target="_blank"
                            rel="noreferrer"
                            data-test="inbox-open-external"
                        >
                            Open on {thread.platform_name}
                            <ArrowUpRight className="size-4" />
                        </a>
                    </Button>
                )}
            </div>

            <div className="flex flex-wrap items-center gap-2">
                <span className="flex min-w-0 items-center gap-2 text-sm text-muted-foreground">
                    <ChannelAvatar channel={thread.channel} size="sm" />
                    <span className="truncate">to {thread.channel.name}</span>
                </span>

                <span className="ml-auto flex flex-wrap items-center gap-2">
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild disabled={!canAssign}>
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                data-test="inbox-assign"
                            >
                                <UserRound className="size-4" />
                                <span className="max-w-32 truncate">
                                    {thread.assignee
                                        ? mine
                                            ? 'Assigned to you'
                                            : thread.assignee.name
                                        : 'Unassigned'}
                                </span>
                                {canAssign && (
                                    <ChevronDown className="size-4" />
                                )}
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent
                            align="end"
                            className="max-h-80 w-60 overflow-y-auto rounded-2xl border-white/10 bg-panel-2 p-1.5"
                        >
                            {!mine && (
                                <DropdownMenuItem
                                    onSelect={() =>
                                        void onUpdate({ assignee_id: me })
                                    }
                                    className="rounded-xl px-3 py-2.5 text-[15px]"
                                >
                                    Assign to me
                                </DropdownMenuItem>
                            )}
                            {thread.assignee !== null &&
                                (can.assignAny || mine) && (
                                    <DropdownMenuItem
                                        onSelect={() =>
                                            void onUpdate({ assignee_id: null })
                                        }
                                        className="rounded-xl px-3 py-2.5 text-[15px]"
                                    >
                                        Unassign
                                    </DropdownMenuItem>
                                )}
                            {can.assignAny && members.length > 1 && (
                                <>
                                    <DropdownMenuSeparator className="bg-white/10" />
                                    {members
                                        .filter((member) => member.id !== me)
                                        .map((member) => (
                                            <DropdownMenuItem
                                                key={member.id}
                                                onSelect={() =>
                                                    void onUpdate({
                                                        assignee_id: member.id,
                                                    })
                                                }
                                                className="rounded-xl px-3 py-2.5 text-[15px]"
                                            >
                                                <span className="truncate">
                                                    {member.name}
                                                </span>
                                                {thread.assignee?.id ===
                                                    member.id && (
                                                    <Check className="ml-auto size-4 shrink-0" />
                                                )}
                                            </DropdownMenuItem>
                                        ))}
                                </>
                            )}
                        </DropdownMenuContent>
                    </DropdownMenu>

                    {canStatus &&
                        thread.status === 'open' &&
                        (thread.snoozed_until === null ? (
                            <SnoozeMenu
                                onSnooze={(until) =>
                                    void onUpdate({ snoozed_until: until })
                                }
                            >
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="secondary"
                                    data-test="inbox-snooze"
                                >
                                    <AlarmClock className="size-4" />
                                    Snooze
                                </Button>
                            </SnoozeMenu>
                        ) : (
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                title="Bring it back to Open now"
                                data-test="inbox-unsnooze"
                                onClick={() =>
                                    void onUpdate({ snoozed_until: null })
                                }
                            >
                                <AlarmClock className="size-4 text-inbox" />
                                Until {snoozeTime(thread.snoozed_until)}
                                <span className="text-muted-foreground">
                                    · Wake
                                </span>
                            </Button>
                        ))}

                    {canStatus && (
                        <Button
                            type="button"
                            size="sm"
                            variant={
                                thread.status === 'open'
                                    ? 'default'
                                    : 'secondary'
                            }
                            onClick={() =>
                                void onUpdate({
                                    status:
                                        thread.status === 'open'
                                            ? 'done'
                                            : 'open',
                                })
                            }
                            data-test="inbox-toggle-status"
                        >
                            {thread.status === 'open' ? (
                                <Check className="size-4" />
                            ) : (
                                <RotateCcw className="size-4" />
                            )}
                            {thread.status === 'open'
                                ? 'Mark done'
                                : 'Open again'}
                        </Button>
                    )}
                </span>
            </div>
        </header>
    );
}

function Messages({
    workspace: _workspace,
    thread,
    messages,
    canAct,
    onRetry,
    onAct,
}: {
    workspace: string;
    thread: InboxThreadDetail;
    messages: InboxMessage[];
    canAct: boolean;
    onRetry: (id: string) => void;
    onAct: (id: string, action: MessageAction) => void;
}) {
    const end = useRef<HTMLDivElement>(null);
    const [deleting, setDeleting] = useState<InboxMessage | null>(null);
    const count = messages.length;

    // Stay at the newest message, when the conversation opens and when one arrives.
    useEffect(() => {
        end.current?.scrollIntoView({ block: 'end' });
    }, [count]);

    return (
        <div className="min-h-0 flex-1 overflow-y-auto px-4 py-5">
            {thread.subject && (
                <div
                    data-test="inbox-subject"
                    className="mx-auto mb-5 grid max-w-xl gap-2 rounded-2xl border border-white/10 bg-panel-2 p-4"
                >
                    <span className="font-mono text-[11px] tracking-wide text-muted-foreground uppercase">
                        {thread.kind === 'mention'
                            ? 'Mentioned in'
                            : 'On your post'}
                    </span>
                    {thread.subject.excerpt && (
                        <p className="line-clamp-3 text-[15px] whitespace-pre-line">
                            {thread.subject.excerpt}
                        </p>
                    )}
                    <span className="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                        {thread.subject.url && (
                            <a
                                href={thread.subject.url}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex items-center gap-1 text-(--c) underline-offset-4 hover:underline"
                            >
                                View on {thread.platform_name}
                                <ArrowUpRight className="size-3.5" />
                            </a>
                        )}
                        {thread.subject.post_id && (
                            <Link
                                href={
                                    editPost({
                                        post: thread.subject.post_id,
                                    }).url
                                }
                                className="text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                            >
                                Open the post in Zenister
                            </Link>
                        )}
                    </span>
                </div>
            )}

            <ol className="grid gap-3">
                <AnimatePresence initial={false}>
                    {messages.map((message) => (
                        <motion.li
                            key={message.id}
                            initial={{ opacity: 0, y: 10 }}
                            animate={{ opacity: 1, y: 0 }}
                            transition={ease}
                            className={cn(
                                'flex',
                                message.type === 'inbound'
                                    ? 'justify-start'
                                    : 'justify-end',
                            )}
                        >
                            <Bubble
                                message={message}
                                canAct={canAct}
                                onRetry={() => onRetry(message.id)}
                                onAct={(action) =>
                                    action === 'delete'
                                        ? setDeleting(message)
                                        : onAct(message.id, action)
                                }
                            />
                        </motion.li>
                    ))}
                </AnimatePresence>
            </ol>
            <div ref={end} />

            <Dialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle className="font-display text-2xl font-extrabold tracking-[-0.02em]">
                            Delete this on {thread.platform_name}?
                        </DialogTitle>
                        <DialogDescription className="text-[15px]">
                            It is removed from {thread.platform_name} itself,
                            for everyone, and cannot be brought back.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => setDeleting(null)}
                        >
                            Keep it
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            data-test="inbox-confirm-delete"
                            onClick={() => {
                                if (deleting) {
                                    onAct(deleting.id, 'delete');
                                }

                                setDeleting(null);
                            }}
                        >
                            Delete
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}

function Bubble({
    message,
    canAct,
    onRetry,
    onAct,
}: {
    message: InboxMessage;
    canAct: boolean;
    onRetry: () => void;
    onAct: (action: MessageAction) => void;
}) {
    const inbound = message.type === 'inbound';
    const note = message.type === 'note';
    const actions = canAct && !message.removed ? message.actions : [];
    const author = personName(message.author, inbound ? 'Someone' : 'You');

    return (
        <article
            data-test={`inbox-message-${message.type}`}
            className={cn(
                'group grid max-w-[min(34rem,88%)] gap-1.5',
                inbound ? 'justify-items-start' : 'justify-items-end',
            )}
        >
            <header className="flex items-center gap-2 px-1 text-xs text-muted-foreground">
                {note && (
                    <span className="inline-flex items-center gap-1 font-semibold text-warn">
                        <StickyNote aria-hidden className="size-3" />
                        Internal note
                    </span>
                )}
                <span className="font-semibold">{author}</span>
                <time dateTime={message.sent_at} className="font-mono">
                    {messageTime(message.sent_at)}
                </time>
            </header>

            <div
                className={cn(
                    'rounded-[18px] px-4 py-2.5 text-[15px] leading-relaxed break-words whitespace-pre-line',
                    inbound && 'rounded-tl-md bg-panel-2',
                    message.type === 'outbound' &&
                        'rounded-tr-md bg-inbox text-primary-foreground',
                    note &&
                        'rounded-tr-md border border-dashed border-warn/50 bg-warn/8',
                    (message.hidden || message.removed) && 'opacity-60',
                    message.status === 'failed' &&
                        'bg-bad/15 text-foreground ring-1 ring-bad/60',
                )}
            >
                {message.removed ? (
                    <span className="italic">Deleted on the platform</span>
                ) : (
                    message.text ||
                    (message.attachments.length === 0 && (
                        <span className="italic opacity-80">No text</span>
                    ))
                )}
                {!message.removed && message.attachments.length > 0 && (
                    <Attachments
                        attachments={message.attachments}
                        className={cn(
                            'whitespace-normal',
                            message.text !== '' && 'mt-2.5',
                        )}
                    />
                )}
            </div>

            {(message.status === 'sending' ||
                message.status === 'failed' ||
                message.hidden ||
                message.liked ||
                message.action_error ||
                actions.length > 0) && (
                <footer className="flex flex-wrap items-center gap-x-3 gap-y-1 px-1 text-xs">
                    {message.status === 'sending' && (
                        <span className="inline-flex items-center gap-1.5 text-muted-foreground">
                            <Spinner className="size-3" />
                            Sending…
                        </span>
                    )}
                    {message.status === 'failed' && (
                        <span
                            role="alert"
                            className="inline-flex items-center gap-1.5 text-bad"
                        >
                            <CircleAlert aria-hidden className="size-3.5" />
                            {message.error?.message ?? 'Not sent.'}
                        </span>
                    )}
                    {message.status === 'failed' && canAct && (
                        <button
                            type="button"
                            onClick={onRetry}
                            data-test="inbox-retry"
                            className="rounded-sm font-semibold underline underline-offset-4 outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                        >
                            Retry
                        </button>
                    )}
                    {message.hidden && !message.removed && (
                        <span className="inline-flex items-center gap-1 text-muted-foreground">
                            <EyeOff aria-hidden className="size-3.5" />
                            Hidden
                        </span>
                    )}
                    {message.action_error && (
                        <span role="alert" className="text-bad">
                            {message.action_error}
                        </span>
                    )}
                    {actions.includes('like') && (
                        <ActionButton
                            label={message.liked ? 'Unlike' : 'Like'}
                            active={message.liked}
                            onClick={() =>
                                onAct(message.liked ? 'unlike' : 'like')
                            }
                        >
                            <Heart
                                className={cn(
                                    'size-3.5',
                                    message.liked && 'fill-inbox text-inbox',
                                )}
                            />
                        </ActionButton>
                    )}
                    {actions.includes('hide') && (
                        <ActionButton
                            label={message.hidden ? 'Unhide' : 'Hide'}
                            onClick={() =>
                                onAct(message.hidden ? 'unhide' : 'hide')
                            }
                        >
                            <EyeOff className="size-3.5" />
                        </ActionButton>
                    )}
                    {actions.includes('delete') && (
                        <ActionButton
                            label="Delete"
                            onClick={() => onAct('delete')}
                        >
                            <Trash2 className="size-3.5" />
                        </ActionButton>
                    )}
                </footer>
            )}
        </article>
    );
}

function ActionButton({
    label,
    active = false,
    onClick,
    children,
}: {
    label: string;
    active?: boolean;
    onClick: () => void;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-pressed={active}
            data-test={`inbox-action-${label.toLowerCase()}`}
            className={cn(
                'inline-flex items-center gap-1 rounded-sm font-semibold outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground',
                active ? 'text-foreground' : 'text-muted-foreground',
            )}
        >
            {children}
            {label}
        </button>
    );
}
