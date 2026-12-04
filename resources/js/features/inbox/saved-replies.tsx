import { ArrowLeft, Pencil, Plus, Search, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { errorMessage, isAbort } from '@/features/posts/api';
import { deleteSavedReply, listSavedReplies, saveSavedReply } from './api';
import type { SavedReply } from './types';

type Props = {
    workspace: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Put a saved reply into the reply box. */
    onPick: (reply: SavedReply) => void;
    /** May create, change and delete saved replies (`saved-reply:manage`). */
    canManage: boolean;
};

type Draft = { id?: string; title: string; body: string };

const field =
    'w-full rounded-2xl border border-white/10 bg-panel-2 px-4 text-[15px] outline-none placeholder:text-muted-foreground/70 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80';

/**
 * The workspace's saved replies: search, pick one for the reply box, and
 * (for those who may) write, change and delete them, all in one dialog.
 */
export function SavedRepliesDialog({
    workspace,
    open,
    onOpenChange,
    onPick,
    canManage,
}: Props) {
    const [replies, setReplies] = useState<SavedReply[] | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [search, setSearch] = useState('');
    const [draft, setDraft] = useState<Draft | null>(null);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (!open) {
            return;
        }

        const controller = new AbortController();

        listSavedReplies(workspace, controller.signal)
            .then((data) => {
                setReplies(data);
                setError(null);
            })
            .catch((problem: unknown) => {
                if (!isAbort(problem)) {
                    setError(errorMessage(problem));
                }
            });

        return () => controller.abort();
    }, [open, workspace]);

    const close = (next: boolean) => {
        if (!next) {
            setDraft(null);
            setSearch('');
        }

        onOpenChange(next);
    };

    const needle = search.trim().toLowerCase();
    const shown = (replies ?? []).filter(
        (reply) =>
            needle === '' ||
            reply.title.toLowerCase().includes(needle) ||
            reply.body.toLowerCase().includes(needle),
    );

    const save = async () => {
        if (!draft) {
            return;
        }

        setSaving(true);

        try {
            const saved = await saveSavedReply(workspace, draft);

            setReplies((current) =>
                [
                    ...(current ?? []).filter((reply) => reply.id !== saved.id),
                    saved,
                ].sort((a, b) => a.title.localeCompare(b.title)),
            );
            setDraft(null);
            toast.success('Saved reply stored.');
        } catch (problem) {
            toast.error(errorMessage(problem));
        } finally {
            setSaving(false);
        }
    };

    const remove = async (reply: SavedReply) => {
        try {
            await deleteSavedReply(workspace, reply.id);
            setReplies(
                (current) =>
                    current?.filter((entry) => entry.id !== reply.id) ?? null,
            );
            toast.success('Saved reply deleted.');
        } catch (problem) {
            toast.error(errorMessage(problem));
        }
    };

    return (
        <Dialog open={open} onOpenChange={close}>
            <DialogContent data-test="saved-replies">
                <DialogHeader>
                    <DialogTitle className="font-display text-2xl font-extrabold tracking-[-0.02em]">
                        {draft
                            ? draft.id
                                ? 'Edit saved reply'
                                : 'New saved reply'
                            : 'Saved replies'}
                    </DialogTitle>
                    <DialogDescription className="text-[15px]">
                        {draft
                            ? 'Use {first_name}, {name} or {channel_name} and they are filled in when you pick the reply.'
                            : 'Pick one to put it in the reply box. You can still change the text before sending.'}
                    </DialogDescription>
                </DialogHeader>

                {draft ? (
                    <form
                        className="grid gap-3"
                        onSubmit={(event) => {
                            event.preventDefault();
                            void save();
                        }}
                    >
                        <input
                            autoFocus
                            aria-label="Title"
                            placeholder="Title, like “Opening hours”"
                            maxLength={80}
                            value={draft.title}
                            onChange={(event) =>
                                setDraft({
                                    ...draft,
                                    title: event.target.value,
                                })
                            }
                            data-test="saved-reply-title"
                            className={`${field} h-12`}
                        />
                        <textarea
                            aria-label="Text"
                            placeholder="Hi {first_name}, thanks for asking…"
                            rows={5}
                            maxLength={5000}
                            value={draft.body}
                            onChange={(event) =>
                                setDraft({ ...draft, body: event.target.value })
                            }
                            data-test="saved-reply-body"
                            className={`${field} resize-y py-3`}
                        />
                        <div className="flex flex-wrap items-center gap-3">
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => setDraft(null)}
                            >
                                <ArrowLeft className="size-4" />
                                Back
                            </Button>
                            <Button
                                type="submit"
                                className="ml-auto"
                                disabled={
                                    saving ||
                                    draft.title.trim() === '' ||
                                    draft.body.trim() === ''
                                }
                                data-test="saved-reply-save"
                            >
                                {saving && <Spinner className="size-4" />}
                                Save
                            </Button>
                        </div>
                    </form>
                ) : (
                    <div className="grid gap-3">
                        <div className="flex items-center gap-2">
                            <div className="relative flex-1">
                                <Search
                                    aria-hidden
                                    className="pointer-events-none absolute top-1/2 left-4 size-4 -translate-y-1/2 text-muted-foreground"
                                />
                                <input
                                    autoFocus
                                    type="search"
                                    aria-label="Search saved replies"
                                    placeholder="Search saved replies"
                                    value={search}
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                    className={`${field} h-12 rounded-full pl-11`}
                                />
                            </div>
                            {canManage && (
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={() =>
                                        setDraft({ title: '', body: '' })
                                    }
                                    data-test="saved-reply-new"
                                >
                                    <Plus className="size-4" />
                                    New
                                </Button>
                            )}
                        </div>

                        {replies === null && error === null && (
                            <div className="grid h-24 place-items-center">
                                <Spinner className="size-5 text-muted-foreground" />
                            </div>
                        )}

                        {error !== null && (
                            <p role="alert" className="text-[15px] text-bad">
                                {error}
                            </p>
                        )}

                        {replies !== null && shown.length === 0 && (
                            <p className="py-4 text-[15px] text-muted-foreground">
                                {replies.length === 0
                                    ? canManage
                                        ? 'No saved replies yet. Write the answers you give most often once, and reuse them here.'
                                        : 'No saved replies yet. An editor or admin can add them.'
                                    : 'No saved reply matches.'}
                            </p>
                        )}

                        <ul className="grid max-h-[46dvh] gap-2 overflow-y-auto">
                            {shown.map((reply) => (
                                <li
                                    key={reply.id}
                                    className="flex items-stretch gap-1 rounded-2xl border border-white/10 bg-panel-2"
                                >
                                    <button
                                        type="button"
                                        onClick={() => {
                                            onPick(reply);
                                            close(false);
                                        }}
                                        data-test="saved-reply-pick"
                                        className="grid min-w-0 flex-1 gap-1 rounded-2xl px-4 py-3 text-left outline-none hover:bg-white/5 focus-visible:ring-2 focus-visible:ring-foreground"
                                    >
                                        <span className="truncate text-[15px] font-semibold">
                                            {reply.title}
                                        </span>
                                        <span className="line-clamp-2 text-sm text-muted-foreground">
                                            {reply.body}
                                        </span>
                                    </button>
                                    {canManage && (
                                        <span className="flex items-center gap-1 pr-2">
                                            <Button
                                                type="button"
                                                size="icon"
                                                variant="ghost"
                                                aria-label={`Edit ${reply.title}`}
                                                onClick={() =>
                                                    setDraft({
                                                        id: reply.id,
                                                        title: reply.title,
                                                        body: reply.body,
                                                    })
                                                }
                                            >
                                                <Pencil className="size-4" />
                                            </Button>
                                            <Button
                                                type="button"
                                                size="icon"
                                                variant="ghost"
                                                aria-label={`Delete ${reply.title}`}
                                                onClick={() =>
                                                    void remove(reply)
                                                }
                                            >
                                                <Trash2 className="size-4" />
                                            </Button>
                                        </span>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
