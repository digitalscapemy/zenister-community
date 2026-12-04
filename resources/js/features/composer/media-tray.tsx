import {
    ArrowLeft,
    ArrowRight,
    FileText,
    Film,
    ImageOff,
    ImagePlus,
    Trash2,
} from 'lucide-react';
import { AnimatePresence, Reorder, motion } from 'motion/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { attachmentFrom, mediaItemFrom } from '@/features/composer/draft';
import type { Attachment } from '@/features/composer/draft';
import { MediaPicker } from '@/features/media/media-picker';
import { thumbnailOf } from '@/features/posts/post-bits';
import { ease, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { MediaItem } from '@/types';

type Props = {
    /** DOM id of the tray, for "jump to field". */
    id: string;
    /** What this tray belongs to, for labels: "Post", "Post 2 of the thread". */
    owner: string;
    media: Attachment[];
    onChange: (media: Attachment[]) => void;
    disabled?: boolean;
    invalid?: boolean;
};

const MAX_FILES = 20;

function Thumb({ attachment }: { attachment: Attachment }) {
    const [failed, setFailed] = useState(false);
    const source = failed ? null : thumbnailOf({ ...attachment, position: 0 });
    const kind = attachment.file?.kind;
    const Icon =
        attachment.file === null
            ? ImageOff
            : kind === 'video'
              ? Film
              : kind === 'document'
                ? FileText
                : ImageOff;

    if (source) {
        return (
            <img
                src={source}
                alt=""
                draggable={false}
                onError={() => setFailed(true)}
                className="size-full object-cover"
            />
        );
    }

    return (
        <span className="grid size-full place-items-center bg-linear-to-br from-white/10 to-transparent text-muted-foreground">
            <Icon className="size-6" />
        </span>
    );
}

/**
 * The files of one post (or one part of a thread): add from the media
 * library, drag to reorder, and pick one to write its alt text, move it
 * with buttons or remove it.
 */
export function MediaTray({
    id,
    owner,
    media,
    onChange,
    disabled = false,
    invalid = false,
}: Props) {
    const [open, setOpen] = useState(false);
    const [picked, setPicked] = useState<string | null>(null);
    const index = media.findIndex((item) => item.media_id === picked);
    const selected = index === -1 ? null : media[index];

    const select = (items: MediaItem[]) => {
        onChange(
            items.map((item) => {
                const kept = media.find(
                    (attachment) => attachment.media_id === item.id,
                );

                return attachmentFrom(item, kept?.alt_text);
            }),
        );
    };

    const move = (from: number, to: number) => {
        if (to < 0 || to >= media.length) {
            return;
        }

        const next = [...media];
        const [item] = next.splice(from, 1);

        next.splice(to, 0, item);
        onChange(next);
    };

    return (
        <div
            id={id}
            tabIndex={-1}
            className={cn(
                'grid gap-3 rounded-2xl outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                invalid && 'ring-1 ring-bad/60',
            )}
        >
            <div className="flex flex-wrap items-start gap-2.5">
                <Reorder.Group
                    as="ul"
                    axis="x"
                    values={media}
                    onReorder={onChange}
                    aria-label={`${owner} media`}
                    className="flex flex-wrap gap-2.5"
                >
                    {media.map((attachment, position) => (
                        <Reorder.Item
                            key={attachment.media_id}
                            value={attachment}
                            drag={disabled ? false : 'x'}
                            transition={spring}
                            whileDrag={{
                                scale: 1.05,
                                boxShadow: '0 14px 30px rgb(0 0 0 / 0.5)',
                            }}
                            className="relative rounded-[14px]"
                        >
                            <button
                                type="button"
                                data-test="media-item"
                                aria-pressed={picked === attachment.media_id}
                                aria-label={`File ${position + 1}: ${attachment.file?.name ?? 'missing file'}${attachment.alt_text ? ', has alt text' : ', no alt text'}`}
                                onClick={() =>
                                    setPicked((current) =>
                                        current === attachment.media_id
                                            ? null
                                            : attachment.media_id,
                                    )
                                }
                                className={cn(
                                    'relative block h-[90px] w-[72px] overflow-hidden rounded-[14px] border border-white/10 bg-panel-2 outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                    picked === attachment.media_id &&
                                        'ring-2 ring-plan',
                                    attachment.file === null && 'border-bad/60',
                                )}
                            >
                                <Thumb attachment={attachment} />
                                <span className="absolute top-1 left-1 grid size-5 place-items-center rounded-full bg-black/70 font-mono text-[10px] text-white">
                                    {position + 1}
                                </span>
                                {attachment.alt_text && (
                                    <span className="absolute right-1 bottom-1 rounded bg-black/70 px-1 font-mono text-[9px] font-medium text-white">
                                        ALT
                                    </span>
                                )}
                            </button>
                        </Reorder.Item>
                    ))}
                </Reorder.Group>

                {!disabled && media.length < MAX_FILES && (
                    <button
                        type="button"
                        data-test="add-media"
                        onClick={() => setOpen(true)}
                        className={cn(
                            'flex items-center gap-2.5 rounded-[14px] border border-dashed border-white/20 text-sm font-semibold text-muted-foreground transition-colors outline-none hover:border-white/40 hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground',
                            media.length === 0
                                ? 'h-14 w-full justify-center px-4'
                                : 'h-[90px] w-[72px] flex-col justify-center gap-1 text-xs',
                        )}
                    >
                        <ImagePlus className="size-5" />
                        {media.length === 0 ? 'Add photos or files' : 'Add'}
                    </button>
                )}
            </div>

            <AnimatePresence initial={false}>
                {selected && (
                    <motion.div
                        key={selected.media_id}
                        initial={{ opacity: 0, height: 0 }}
                        animate={{
                            opacity: 1,
                            height: 'auto',
                            transition: ease,
                        }}
                        exit={{
                            opacity: 0,
                            height: 0,
                            transition: { duration: 0.12 },
                        }}
                        className="overflow-hidden"
                    >
                        <div className="grid gap-3 rounded-2xl border border-white/10 bg-panel-2 p-3.5">
                            <p className="truncate text-sm font-semibold">
                                {selected.file?.name ?? 'This file is gone'}
                            </p>
                            {selected.file === null ? (
                                <p className="text-sm text-bad">
                                    It was deleted from the media library.
                                    Remove it from the post.
                                </p>
                            ) : (
                                <div className="grid gap-1.5">
                                    <Label
                                        htmlFor={`${id}-alt`}
                                        className="text-sm"
                                    >
                                        Alt text
                                    </Label>
                                    <textarea
                                        id={`${id}-alt`}
                                        data-test="media-alt"
                                        rows={2}
                                        maxLength={2000}
                                        disabled={disabled}
                                        value={selected.alt_text ?? ''}
                                        placeholder={
                                            selected.file.alt_text ??
                                            'Describe it for people who cannot see it'
                                        }
                                        onChange={(event) =>
                                            onChange(
                                                media.map((item) =>
                                                    item.media_id ===
                                                    selected.media_id
                                                        ? {
                                                              ...item,
                                                              alt_text:
                                                                  event.target
                                                                      .value,
                                                          }
                                                        : item,
                                                ),
                                            )
                                        }
                                        className="w-full resize-y rounded-xl border border-white/10 bg-panel px-3 py-2 text-[15px] outline-none placeholder:text-muted-foreground/70 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 disabled:opacity-60"
                                    />
                                </div>
                            )}
                            {!disabled && (
                                <div className="flex flex-wrap gap-2">
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        disabled={index === 0}
                                        onClick={() => move(index, index - 1)}
                                    >
                                        <ArrowLeft />
                                        Earlier
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        disabled={index === media.length - 1}
                                        onClick={() => move(index, index + 1)}
                                    >
                                        Later
                                        <ArrowRight />
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        data-test="media-remove"
                                        className="ml-auto text-muted-foreground hover:text-bad"
                                        onClick={() => {
                                            onChange(
                                                media.filter(
                                                    (item) =>
                                                        item.media_id !==
                                                        selected.media_id,
                                                ),
                                            );
                                            setPicked(null);
                                        }}
                                    >
                                        <Trash2 />
                                        Remove
                                    </Button>
                                </div>
                            )}
                        </div>
                    </motion.div>
                )}
            </AnimatePresence>

            <MediaPicker
                open={open}
                onOpenChange={setOpen}
                onSelect={select}
                max={MAX_FILES}
                initialSelection={media
                    .map(mediaItemFrom)
                    .filter((item): item is MediaItem => item !== null)}
                title={`Media for ${owner.toLowerCase()}`}
                confirmLabel={(count) =>
                    count === 1 ? 'Use 1 file' : `Use ${count} files`
                }
            />
        </div>
    );
}
