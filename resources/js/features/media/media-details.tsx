import { ArrowLeft, Check, Trash2 } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { FieldError, fieldClass } from '@/components/zen/form';
import { deleteMedia, updateAltText } from '@/features/media/api';
import {
    KIND_LABEL,
    formatBytes,
    formatDuration,
} from '@/features/media/format';
import { MediaPreview } from '@/features/media/media-tile';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { MediaItem } from '@/types';

const ALT_LIMIT = 1000;

type Props = {
    media: MediaItem;
    workspace: string;
    onClose: () => void;
    onUpdated: (media: MediaItem) => void;
    onDeleted: (media: MediaItem) => void;
};

/** One file up close: what it is, its alt text, and deleting it. */
export function MediaDetails({
    media,
    workspace,
    onClose,
    onUpdated,
    onDeleted,
}: Props) {
    const [altText, setAltText] = useState(media.alt_text ?? '');
    const [saving, setSaving] = useState(false);
    const [saved, setSaved] = useState(false);
    const [confirming, setConfirming] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const changed = altText.trim() !== (media.alt_text ?? '');

    const save = (event: FormEvent) => {
        event.preventDefault();
        setSaving(true);
        setError(null);

        updateAltText(workspace, media.id, altText)
            .then((updated) => {
                onUpdated(updated);
                setAltText(updated.alt_text ?? '');
                setSaved(true);
            })
            .catch((reason: unknown) =>
                setError(
                    reason instanceof Error
                        ? reason.message
                        : 'The alt text could not be saved.',
                ),
            )
            .finally(() => setSaving(false));
    };

    const remove = () => {
        setDeleting(true);
        setError(null);

        deleteMedia(workspace, media.id)
            .then(() => onDeleted(media))
            .catch((reason: unknown) => {
                setError(
                    reason instanceof Error
                        ? reason.message
                        : 'The file could not be deleted.',
                );
                setDeleting(false);
                setConfirming(false);
            });
    };

    const facts = [
        KIND_LABEL[media.kind],
        formatBytes(media.size_bytes),
        media.width && media.height ? `${media.width} × ${media.height}` : null,
        media.duration_ms ? formatDuration(media.duration_ms) : null,
    ].filter(Boolean);

    return (
        <motion.aside
            initial={{ opacity: 0, x: 24 }}
            animate={{ opacity: 1, x: 0 }}
            exit={{ opacity: 0, x: 24 }}
            transition={ease}
            aria-label={`Details of ${media.filename}`}
            data-test="media-details"
            className="absolute inset-0 z-10 flex flex-col gap-4 overflow-y-auto bg-panel p-5 md:static md:z-auto md:w-[320px] md:shrink-0 md:border-l md:border-white/10"
        >
            <button
                type="button"
                onClick={onClose}
                className="inline-flex h-10 items-center gap-2 self-start rounded-full pr-3 pl-1 text-sm font-semibold text-muted-foreground outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
            >
                <ArrowLeft className="size-4" />
                Back to library
            </button>

            <div className="aspect-video w-full shrink-0 overflow-hidden rounded-2xl bg-panel-2">
                <MediaPreview media={media} className="object-contain" />
            </div>

            <div className="min-w-0">
                <h3 className="font-display text-lg leading-tight font-extrabold tracking-[-0.01em] break-words">
                    {media.filename}
                </h3>
                <p className="mt-1 font-mono text-[12.5px] text-muted-foreground">
                    {facts.join(' · ')}
                </p>
                {media.uploaded_by && (
                    <p className="mt-0.5 text-[13px] text-muted-foreground">
                        Uploaded by {media.uploaded_by.name}
                    </p>
                )}
            </div>

            <form onSubmit={save} className="grid gap-2">
                <div className="flex items-baseline justify-between gap-3">
                    <Label htmlFor="media-alt-text" className="text-[15px]">
                        Alt text
                    </Label>
                    <span className="font-mono text-xs text-muted-foreground">
                        {altText.length}/{ALT_LIMIT}
                    </span>
                </div>
                <textarea
                    id="media-alt-text"
                    name="alt_text"
                    data-test="media-alt-text"
                    rows={4}
                    maxLength={ALT_LIMIT}
                    value={altText}
                    disabled={!media.can_manage}
                    onChange={(event) => {
                        setAltText(event.target.value);
                        setSaved(false);
                    }}
                    placeholder="Describe what is in it, for people who cannot see it."
                    className={cn(
                        fieldClass,
                        'h-auto min-h-28 w-full resize-y border py-3 text-[15px] leading-snug outline-none disabled:cursor-not-allowed disabled:opacity-60 md:text-[15px]',
                    )}
                />
                {media.can_manage ? (
                    <div className="flex items-center gap-3">
                        <Button
                            type="submit"
                            size="sm"
                            data-test="media-alt-save"
                            disabled={!changed || saving}
                        >
                            {saving && <Spinner />}
                            Save alt text
                        </Button>
                        <AnimatePresence>
                            {saved && !changed && (
                                <motion.span
                                    role="status"
                                    initial={{ opacity: 0, x: -6 }}
                                    animate={{ opacity: 1, x: 0 }}
                                    exit={{ opacity: 0 }}
                                    transition={ease}
                                    className="inline-flex items-center gap-1.5 text-sm font-medium text-ok"
                                >
                                    <Check className="size-4" />
                                    Saved
                                </motion.span>
                            )}
                        </AnimatePresence>
                    </div>
                ) : (
                    <p className="text-[13px] text-muted-foreground">
                        Only the member who uploaded this file, or an editor,
                        can change it.
                    </p>
                )}
            </form>

            <FieldError message={error ?? undefined} />

            {media.can_manage && (
                <div className="mt-auto border-t border-white/10 pt-4">
                    {confirming ? (
                        <div className="grid gap-3">
                            <p className="text-sm text-muted-foreground">
                                Delete{' '}
                                <strong className="text-foreground">
                                    {media.filename}
                                </strong>{' '}
                                from the library? Posts that are already
                                published are not affected.
                            </p>
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    data-test="media-delete-confirm"
                                    disabled={deleting}
                                    onClick={remove}
                                >
                                    {deleting && <Spinner />}
                                    Delete file
                                </Button>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    disabled={deleting}
                                    onClick={() => setConfirming(false)}
                                >
                                    Keep it
                                </Button>
                            </div>
                        </div>
                    ) : (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            data-test="media-delete"
                            onClick={() => setConfirming(true)}
                            className="text-bad hover:bg-bad/10"
                        >
                            <Trash2 />
                            Delete
                        </Button>
                    )}
                </div>
            )}
        </motion.aside>
    );
}
