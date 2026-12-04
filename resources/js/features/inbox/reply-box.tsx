import {
    ArrowUpRight,
    BookmarkPlus,
    Check,
    Send,
    StickyNote,
} from 'lucide-react';
import { motion } from 'motion/react';
import { useState } from 'react';
import type { RefObject } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { fillSavedReply } from './format';
import { SavedRepliesDialog } from './saved-replies';
import type { InboxThreadDetail } from './types';

export type ReplyMode = 'reply' | 'note';

type Props = {
    workspace: string;
    thread: InboxThreadDetail;
    mode: ReplyMode;
    onMode: (mode: ReplyMode) => void;
    inputRef: RefObject<HTMLTextAreaElement | null>;
    canReply: boolean;
    canNote: boolean;
    canManageSaved: boolean;
    onReply: (
        text: string,
        options: { markDone: boolean; savedReplyId: string | null },
    ) => Promise<boolean>;
    onNote: (text: string) => Promise<boolean>;
};

/**
 * Where an answer is written. Two modes: a reply that goes to the platform,
 * and an internal note that never leaves Zenister. Render it with the
 * thread's ID as `key`: a draft belongs to the conversation it was written in. `/` on an empty box opens
 * the saved replies; Ctrl or Cmd + Enter sends.
 */
export function ReplyBox({
    workspace,
    thread,
    mode,
    onMode,
    inputRef,
    canReply,
    canNote,
    canManageSaved,
    onReply,
    onNote,
}: Props) {
    const [text, setText] = useState('');
    const [savedId, setSavedId] = useState<string | null>(null);
    const [sending, setSending] = useState(false);
    const [savedOpen, setSavedOpen] = useState(false);

    const replying = mode === 'reply';
    const blocked = replying && !thread.can_reply;
    const max = replying ? thread.reply_max : 5000;
    const over = max !== null && text.length > max;
    const ready = text.trim() !== '' && !over && !sending && !blocked;

    const send = async (markDone: boolean) => {
        if (!ready) {
            return;
        }

        setSending(true);

        const sent = replying
            ? await onReply(text, { markDone, savedReplyId: savedId })
            : await onNote(text);

        setSending(false);

        if (sent) {
            setText('');
            setSavedId(null);
            inputRef.current?.focus();
        }
    };

    const modes: { value: ReplyMode; label: string; allowed: boolean }[] = [
        { value: 'reply', label: 'Reply', allowed: canReply },
        { value: 'note', label: 'Internal note', allowed: canNote },
    ];

    if (!canReply && !canNote) {
        return (
            <p className="border-t border-white/10 p-4 text-sm text-muted-foreground">
                Your role can read the inbox but not answer. An editor or admin
                can reply here.
            </p>
        );
    }

    return (
        <div
            className={cn(
                'grid gap-3 border-t border-white/10 p-4',
                !replying && 'bg-warn/5',
            )}
        >
            <div className="flex flex-wrap items-center gap-2">
                <div
                    role="group"
                    aria-label="Write"
                    className="inline-flex rounded-full bg-panel-2 p-1"
                >
                    {modes
                        .filter((item) => item.allowed)
                        .map(({ value, label }) => (
                            <button
                                key={value}
                                type="button"
                                aria-pressed={mode === value}
                                data-test={`inbox-mode-${value}`}
                                onClick={() => onMode(value)}
                                className={cn(
                                    'relative flex h-9 items-center gap-2 rounded-full px-4 text-sm font-semibold outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                    mode === value
                                        ? 'text-primary-foreground'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {mode === value && (
                                    <motion.span
                                        layoutId="inbox-mode"
                                        transition={spring}
                                        className={cn(
                                            'absolute inset-0 rounded-full',
                                            value === 'note'
                                                ? 'bg-warn'
                                                : 'bg-inbox',
                                        )}
                                    />
                                )}
                                {value === 'note' && (
                                    <StickyNote className="relative size-4" />
                                )}
                                <span className="relative">{label}</span>
                            </button>
                        ))}
                </div>
                {replying && !blocked && (
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="ml-auto"
                        onClick={() => setSavedOpen(true)}
                        data-test="inbox-saved-replies"
                    >
                        <BookmarkPlus className="size-4" />
                        Saved replies
                    </Button>
                )}
            </div>

            {blocked ? (
                <div
                    data-test="inbox-reply-blocked"
                    className="grid justify-items-start gap-3 rounded-2xl border border-white/10 bg-panel-2 p-4"
                >
                    <p className="text-[15px] text-muted-foreground">
                        {thread.reply_blocked?.message ??
                            'A reply cannot be sent from here.'}
                    </p>
                    {thread.external_url && (
                        <Button asChild size="sm" variant="secondary">
                            <a
                                href={thread.external_url}
                                target="_blank"
                                rel="noreferrer"
                            >
                                Open on {thread.platform_name}
                                <ArrowUpRight className="size-4" />
                            </a>
                        </Button>
                    )}
                </div>
            ) : (
                <>
                    <textarea
                        ref={inputRef}
                        aria-label={replying ? 'Your reply' : 'Internal note'}
                        data-test="inbox-reply-text"
                        rows={3}
                        value={text}
                        placeholder={
                            replying
                                ? `Reply on ${thread.platform_name}. Press / for saved replies.`
                                : 'Only your team sees this note.'
                        }
                        onChange={(event) => setText(event.target.value)}
                        onKeyDown={(event) => {
                            if (
                                event.key === 'Enter' &&
                                (event.metaKey || event.ctrlKey)
                            ) {
                                event.preventDefault();
                                void send(false);
                            } else if (
                                event.key === '/' &&
                                replying &&
                                text === ''
                            ) {
                                event.preventDefault();
                                setSavedOpen(true);
                            }
                        }}
                        aria-invalid={over}
                        className="max-h-60 min-h-24 w-full resize-y rounded-2xl border border-white/10 bg-panel-2 px-4 py-3 text-base outline-none placeholder:text-muted-foreground/70 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 aria-invalid:border-bad"
                    />
                    <div className="flex flex-wrap items-center gap-2">
                        {max !== null && (
                            <span
                                className={cn(
                                    'font-mono text-xs',
                                    over ? 'text-bad' : 'text-muted-foreground',
                                )}
                            >
                                {text.length} / {max}
                            </span>
                        )}
                        <span className="ml-auto flex flex-wrap items-center gap-2">
                            {replying && thread.status === 'open' && (
                                <Button
                                    type="button"
                                    variant="secondary"
                                    disabled={!ready}
                                    onClick={() => void send(true)}
                                    data-test="inbox-send-done"
                                >
                                    <Check className="size-4" />
                                    Send and mark done
                                </Button>
                            )}
                            <Button
                                type="button"
                                disabled={!ready}
                                onClick={() => void send(false)}
                                data-test="inbox-send"
                                className={cn(
                                    !replying &&
                                        'bg-warn text-primary-foreground hover:bg-warn/90',
                                    replying &&
                                        'bg-inbox text-primary-foreground hover:bg-inbox/90',
                                )}
                            >
                                {sending ? (
                                    <Spinner className="size-4" />
                                ) : replying ? (
                                    <Send className="size-4" />
                                ) : (
                                    <StickyNote className="size-4" />
                                )}
                                {replying ? 'Send' : 'Add note'}
                            </Button>
                        </span>
                    </div>
                </>
            )}

            <SavedRepliesDialog
                workspace={workspace}
                open={savedOpen}
                onOpenChange={setSavedOpen}
                canManage={canManageSaved}
                onPick={(reply) => {
                    setText(fillSavedReply(reply.body, thread));
                    setSavedId(reply.id);
                    window.setTimeout(() => inputRef.current?.focus(), 50);
                }}
            />
        </div>
    );
}
