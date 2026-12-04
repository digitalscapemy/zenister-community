import { Check, FileText, Film, ImageOff, Pencil } from 'lucide-react';
import { motion } from 'motion/react';
import { useState } from 'react';
import {
    KIND_LABEL,
    formatBytes,
    formatDuration,
} from '@/features/media/format';
import { spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { MediaItem } from '@/types';

/** The picture for a media item: its thumbnail, or an icon when it has none. */
export function MediaPreview({
    media,
    className,
}: {
    media: MediaItem;
    className?: string;
}) {
    const [failed, setFailed] = useState(false);
    const source =
        media.thumbnail_url ??
        (media.kind === 'image' || media.kind === 'gif' ? media.url : null);

    if (source && !failed) {
        return (
            <img
                src={source}
                alt={media.alt_text ?? ''}
                loading="lazy"
                draggable={false}
                onError={() => setFailed(true)}
                className={cn('size-full object-cover', className)}
            />
        );
    }

    const Icon =
        media.kind === 'video'
            ? Film
            : media.kind === 'document'
              ? FileText
              : ImageOff;

    return (
        <span
            className={cn(
                'grid size-full place-items-center bg-linear-to-br from-white/[0.07] to-transparent text-muted-foreground',
                className,
            )}
        >
            <Icon className="size-8" />
        </span>
    );
}

type Props = {
    media: MediaItem;
    /** Position in the grid, for the staggered entrance. */
    index: number;
    /** 1-based position in the selection; 0 when not selected. */
    order: number;
    /** Show the position in the selection (false: a tick, when only one can be picked). */
    numbered: boolean;
    /** False when the selection is full and this one is not in it. */
    selectable: boolean;
    onToggle: (media: MediaItem) => void;
    onDetails: (media: MediaItem) => void;
};

/** One file in the grid: click to pick it, the pencil opens its details. */
export function MediaTile({
    media,
    index,
    order,
    numbered,
    selectable,
    onToggle,
    onDetails,
}: Props) {
    const selected = order > 0;
    const processing = media.status !== 'ready';

    return (
        <motion.li
            layout
            // Driven by the tile itself, not by the grid: tiles come and go
            // (uploads, deletes, more pages) long after the grid appeared.
            initial={{ opacity: 0, y: 14 }}
            animate={{
                opacity: 1,
                y: 0,
                transition: { ...spring, delay: Math.min(index, 11) * 0.035 },
            }}
            exit={{ opacity: 0, scale: 0.9 }}
            className="group relative"
            data-test="media-tile"
            data-media-id={media.id}
            data-selected={selected}
        >
            <motion.button
                type="button"
                whileTap={{ scale: 0.97 }}
                transition={spring}
                disabled={processing || (!selected && !selectable)}
                aria-pressed={selected}
                aria-label={`${selected ? 'Remove' : 'Select'} ${media.filename}`}
                onClick={() => onToggle(media)}
                className={cn(
                    'relative block aspect-square w-full overflow-hidden rounded-[18px] border-2 bg-panel-2 outline-none focus-visible:ring-2 focus-visible:ring-foreground focus-visible:ring-offset-2 focus-visible:ring-offset-panel disabled:cursor-not-allowed',
                    selected
                        ? 'border-(--c)'
                        : 'border-transparent hover:border-white/25',
                    !selected && !selectable && 'opacity-40',
                )}
            >
                <MediaPreview
                    media={media}
                    className={cn(
                        'transition-transform duration-300',
                        selectable && 'group-hover:scale-[1.04]',
                    )}
                />

                <span className="pointer-events-none absolute inset-x-0 bottom-0 flex items-end justify-between gap-2 bg-linear-to-t from-black/75 to-transparent px-2.5 pt-8 pb-2 text-left">
                    <span className="min-w-0">
                        <span className="block truncate text-[12.5px] font-semibold text-white">
                            {media.filename}
                        </span>
                        <span className="block font-mono text-[11px] text-white/70">
                            {processing
                                ? 'Checking…'
                                : media.duration_ms
                                  ? formatDuration(media.duration_ms)
                                  : formatBytes(media.size_bytes)}
                        </span>
                    </span>
                    {media.kind !== 'image' && (
                        <span className="shrink-0 rounded-full bg-black/60 px-2 py-0.5 text-[10.5px] font-semibold tracking-wide text-white uppercase">
                            {KIND_LABEL[media.kind]}
                        </span>
                    )}
                </span>

                <span
                    aria-hidden
                    className={cn(
                        'absolute top-2 left-2 grid size-7 place-items-center rounded-full border-2 text-xs font-bold transition-colors',
                        selected
                            ? 'border-(--c) bg-(--c) text-primary-foreground'
                            : 'border-white/70 bg-black/35 text-transparent',
                    )}
                >
                    {selected ? (
                        <motion.span
                            key={order}
                            initial={{ scale: 0.4 }}
                            animate={{ scale: 1 }}
                            transition={spring}
                        >
                            {numbered ? order : <Check className="size-4" />}
                        </motion.span>
                    ) : null}
                </span>
            </motion.button>

            <button
                type="button"
                onClick={() => onDetails(media)}
                aria-label={`Details of ${media.filename}`}
                data-test="media-details-open"
                className="absolute top-1.5 right-1.5 grid size-10 place-items-center rounded-full bg-black/55 text-white opacity-100 backdrop-blur-sm transition-opacity outline-none hover:bg-black/80 focus-visible:opacity-100 focus-visible:ring-2 focus-visible:ring-foreground sm:opacity-0 sm:group-hover:opacity-100"
            >
                <Pencil className="size-4" />
            </button>
        </motion.li>
    );
}
