import {
    CircleAlert,
    FileText,
    Images,
    Link2,
    Plus,
    Trash2,
    TriangleAlert,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { ChannelSelect } from '@/features/batch/channel-select';
import { errorsOf, isOpen, warningsOf } from '@/features/batch/rows';
import { MediaPicker } from '@/features/media/media-picker';
import { cn } from '@/lib/utils';
import type {
    BatchField,
    BatchRow,
    BatchRowChanges,
    BatchRowMedia,
    ComposerChannel,
    MediaItem,
} from '@/types';

type Props = {
    row: BatchRow;
    channels: ComposerChannel[];
    /** The batch's default channels. */
    defaults: string[];
    /** False = look only. */
    editable: boolean;
    onSave: (id: string, changes: BatchRowChanges) => void;
    onRemove: (id: string) => void;
    onClose: () => void;
};

const field =
    'w-full min-w-0 rounded-2xl border border-white/10 bg-panel-2 px-3.5 text-[15px] outline-none placeholder:text-muted-foreground/60 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 disabled:opacity-60 aria-invalid:border-bad';

const label = 'text-[13px] font-semibold text-muted-foreground';

/** A file picked from the library, in the shape a row shows it. */
function fromLibrary(item: MediaItem): BatchRowMedia {
    return {
        value: item.id,
        kind: 'file',
        file: {
            id: item.id,
            kind: item.kind,
            mime_type: item.content_type,
            size_bytes: item.size_bytes,
            width: item.width,
            height: item.height,
            duration_ms: item.duration_ms,
            alt_text: item.alt_text,
            ready: item.status === 'ready',
            name: item.filename,
            url: item.url ?? '',
            thumbnail_url: item.thumbnail_url,
        },
    };
}

/**
 * One row with everything it has: the whole caption, its media, the kind
 * of post, title and link, and every issue in full.
 */
export function RowDialog({
    row,
    channels,
    defaults,
    editable,
    onSave,
    onRemove,
    onClose,
}: Props) {
    const open = editable && isOpen(row);

    const [text, setText] = useState(row.text);
    const [date, setDate] = useState(row.date);
    const [time, setTime] = useState(row.time);
    const [channelIds, setChannelIds] = useState(row.channel_ids);
    const [media, setMedia] = useState(row.media);
    const [postType, setPostType] = useState(row.post_type);
    const [title, setTitle] = useState(row.title);
    const [link, setLink] = useState(row.link);
    const [newLink, setNewLink] = useState('');
    const [picking, setPicking] = useState(false);

    const errors = errorsOf(row);
    const warnings = warningsOf(row);
    const wrong = (...fields: BatchField[]) =>
        errors.some((issue) => fields.includes(issue.field)) || undefined;

    const going = channelIds.length > 0 ? channelIds : defaults;
    const kinds = new Map<string, string>();

    for (const channel of channels) {
        if (going.includes(channel.id)) {
            for (const type of channel.post_types) {
                kinds.set(type.key, type.label);
            }
        }
    }

    if (postType !== '' && !kinds.has(postType)) {
        kinds.set(postType, postType);
    }

    const addLink = () => {
        const value = newLink.trim();

        if (value !== '' && !media.some((item) => item.value === value)) {
            setMedia([...media, { value, kind: 'link', file: null }]);
        }

        setNewLink('');
    };

    const save = () => {
        const changes: BatchRowChanges = {};
        const values = media.map((item) => item.value);

        if (text.trim() !== row.text) {
            changes.text = text.trim();
        }

        if (date.trim() !== row.date) {
            changes.date = date.trim();
        }

        if (time.trim() !== row.time) {
            changes.time = time.trim();
        }

        if (channelIds.join() !== row.channel_ids.join()) {
            changes.channel_ids = channelIds;
        }

        if (
            values.join('\n') !== row.media.map((item) => item.value).join('\n')
        ) {
            changes.media = values;
        }

        if (postType !== row.post_type) {
            changes.post_type = postType;
        }

        if (title.trim() !== row.title) {
            changes.title = title.trim();
        }

        if (link.trim() !== row.link) {
            changes.link = link.trim();
        }

        if (Object.keys(changes).length > 0) {
            onSave(row.id, changes);
        }

        onClose();
    };

    return (
        <>
            <Dialog open onOpenChange={(next) => !next && onClose()}>
                <DialogContent
                    data-test="batch-row-dialog"
                    className="sm:max-w-2xl"
                >
                    <DialogHeader>
                        <DialogTitle>Row {row.row_no}</DialogTitle>
                        <DialogDescription>
                            {row.status === 'scheduled'
                                ? 'This row is a scheduled post now. Change it from Plan.'
                                : open
                                  ? 'One row is one post. It is checked again when you save.'
                                  : 'This row cannot be changed right now.'}
                        </DialogDescription>
                    </DialogHeader>

                    {(errors.length > 0 || warnings.length > 0) && (
                        <ul
                            data-test="batch-row-issues"
                            className="grid gap-1.5 rounded-2xl border border-white/10 bg-panel-2 p-3.5"
                        >
                            {[...errors, ...warnings].map((issue, index) => (
                                <li
                                    key={`${issue.code}-${index}`}
                                    className={cn(
                                        'flex items-start gap-2 text-sm font-medium',
                                        issue.severity === 'error'
                                            ? 'text-bad'
                                            : 'text-warn',
                                    )}
                                >
                                    {issue.severity === 'error' ? (
                                        <CircleAlert className="mt-0.5 size-4 shrink-0" />
                                    ) : (
                                        <TriangleAlert className="mt-0.5 size-4 shrink-0" />
                                    )}
                                    <span className="text-pretty">
                                        {issue.message}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}

                    <div className="grid gap-4">
                        <label className="grid gap-1.5">
                            <span className={label}>Caption</span>
                            <textarea
                                value={text}
                                onChange={(event) =>
                                    setText(event.target.value)
                                }
                                disabled={!open}
                                rows={5}
                                aria-invalid={wrong('text')}
                                data-test="batch-row-text"
                                placeholder="Write the caption"
                                className={cn(
                                    field,
                                    'resize-y py-3 leading-snug',
                                )}
                            />
                        </label>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <label className="grid gap-1.5">
                                <span className={label}>Day</span>
                                <input
                                    type={
                                        date === '' ||
                                        /^\d{4}-\d{2}-\d{2}$/.test(date)
                                            ? 'date'
                                            : 'text'
                                    }
                                    value={date}
                                    onChange={(event) =>
                                        setDate(event.target.value)
                                    }
                                    disabled={!open}
                                    aria-invalid={wrong('date')}
                                    placeholder="2026-12-01"
                                    className={cn(field, 'h-11')}
                                />
                            </label>
                            <label className="grid gap-1.5">
                                <span className={label}>Time</span>
                                <input
                                    type={
                                        time === '' ||
                                        /^\d{2}:\d{2}$/.test(time)
                                            ? 'time'
                                            : 'text'
                                    }
                                    value={time}
                                    onChange={(event) =>
                                        setTime(event.target.value)
                                    }
                                    disabled={!open}
                                    aria-invalid={wrong('time')}
                                    placeholder="09:00"
                                    className={cn(field, 'h-11')}
                                />
                            </label>
                        </div>

                        <div className="grid gap-1.5">
                            <span className={label}>Channels</span>
                            <ChannelSelect
                                channels={channels}
                                value={channelIds}
                                fallback={defaults}
                                onChange={setChannelIds}
                                placeholder={
                                    row.unmatched_channels.length > 0
                                        ? `Not found: ${row.unmatched_channels.join(', ')}`
                                        : 'Pick channels'
                                }
                                label={`Channels of row ${row.row_no}`}
                                disabled={!open}
                                invalid={wrong('channels') === true}
                                size="field"
                            />
                            {channelIds.length === 0 && defaults.length > 0 && (
                                <span className="text-[13px] text-muted-foreground">
                                    Goes to the default channels of the batch.
                                </span>
                            )}
                        </div>

                        <div className="grid gap-2">
                            <span className={label}>Media</span>
                            {media.length > 0 && (
                                <ul className="grid gap-1.5">
                                    {media.map((item) => (
                                        <li
                                            key={item.value}
                                            className="flex items-center gap-2.5 rounded-2xl border border-white/10 bg-panel-2 p-2"
                                        >
                                            {item.file?.thumbnail_url ? (
                                                <img
                                                    src={
                                                        item.file.thumbnail_url
                                                    }
                                                    alt=""
                                                    className="size-10 shrink-0 rounded-lg object-cover"
                                                />
                                            ) : (
                                                <span className="grid size-10 shrink-0 place-items-center rounded-lg bg-white/8 text-muted-foreground">
                                                    {item.kind === 'link' ? (
                                                        <Link2 className="size-4.5" />
                                                    ) : (
                                                        <FileText className="size-4.5" />
                                                    )}
                                                </span>
                                            )}
                                            <span className="min-w-0 flex-1">
                                                <span className="block truncate text-sm">
                                                    {item.file?.name ??
                                                        item.value}
                                                </span>
                                                <span className="block text-[12.5px] text-muted-foreground">
                                                    {item.kind === 'link' &&
                                                    !item.file
                                                        ? 'Imported into your media library when you schedule'
                                                        : item.kind ===
                                                                'file' &&
                                                            !item.file
                                                          ? 'Not in your media library'
                                                          : 'In your media library'}
                                                </span>
                                            </span>
                                            {open && (
                                                <button
                                                    type="button"
                                                    aria-label="Remove this file"
                                                    onClick={() =>
                                                        setMedia(
                                                            media.filter(
                                                                (other) =>
                                                                    other.value !==
                                                                    item.value,
                                                            ),
                                                        )
                                                    }
                                                    className="grid size-9 shrink-0 place-items-center rounded-full text-muted-foreground outline-none hover:bg-white/8 hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                                                >
                                                    <X className="size-4" />
                                                </button>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {open && (
                                <div className="flex flex-wrap items-center gap-2">
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        onClick={() => setPicking(true)}
                                    >
                                        <Images />
                                        From library
                                    </Button>
                                    <div className="flex min-w-56 flex-1 items-center gap-2">
                                        <input
                                            type="url"
                                            value={newLink}
                                            onChange={(event) =>
                                                setNewLink(event.target.value)
                                            }
                                            onKeyDown={(event) => {
                                                if (event.key === 'Enter') {
                                                    event.preventDefault();
                                                    addLink();
                                                }
                                            }}
                                            aria-label="Media link"
                                            aria-invalid={wrong('media')}
                                            placeholder="https://… link to an image or video"
                                            className={cn(
                                                field,
                                                'h-10 text-sm',
                                            )}
                                        />
                                        <Button
                                            type="button"
                                            size="icon"
                                            variant="secondary"
                                            aria-label="Add this link"
                                            disabled={newLink.trim() === ''}
                                            onClick={addLink}
                                        >
                                            <Plus />
                                        </Button>
                                    </div>
                                </div>
                            )}
                        </div>

                        <div className="grid gap-4 sm:grid-cols-3">
                            <label className="grid gap-1.5">
                                <span className={label}>Kind of post</span>
                                <select
                                    value={postType}
                                    onChange={(event) =>
                                        setPostType(event.target.value)
                                    }
                                    disabled={!open}
                                    aria-invalid={wrong('post_type')}
                                    className={cn(field, 'h-11')}
                                >
                                    <option value="">
                                        Each channel's usual
                                    </option>
                                    {[...kinds].map(([key, name]) => (
                                        <option key={key} value={key}>
                                            {name}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="grid gap-1.5">
                                <span className={label}>Title</span>
                                <input
                                    type="text"
                                    value={title}
                                    onChange={(event) =>
                                        setTitle(event.target.value)
                                    }
                                    disabled={!open}
                                    aria-invalid={wrong('title')}
                                    placeholder="Optional"
                                    className={cn(field, 'h-11')}
                                />
                            </label>
                            <label className="grid gap-1.5">
                                <span className={label}>Link</span>
                                <input
                                    type="url"
                                    value={link}
                                    onChange={(event) =>
                                        setLink(event.target.value)
                                    }
                                    disabled={!open}
                                    aria-invalid={wrong('link')}
                                    placeholder="Optional"
                                    className={cn(field, 'h-11')}
                                />
                            </label>
                        </div>
                        <p className="-mt-2 text-[13px] text-pretty text-muted-foreground">
                            Title and link are used by channels that take them,
                            like YouTube and Pinterest. Other channels ignore
                            them.
                        </p>
                    </div>

                    <DialogFooter className="sm:justify-between">
                        {open ? (
                            <Button
                                type="button"
                                variant="ghost"
                                className="text-bad hover:text-bad"
                                onClick={() => {
                                    onRemove(row.id);
                                    onClose();
                                }}
                            >
                                <Trash2 />
                                Remove row
                            </Button>
                        ) : (
                            <span />
                        )}
                        <div className="flex gap-2">
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={onClose}
                            >
                                {open ? 'Cancel' : 'Close'}
                            </Button>
                            {open && (
                                <Button
                                    type="button"
                                    data-test="batch-row-save"
                                    onClick={save}
                                >
                                    Save row
                                </Button>
                            )}
                        </div>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {picking && (
                <MediaPicker
                    open
                    onOpenChange={(next) => !next && setPicking(false)}
                    onSelect={(items) => {
                        const known = new Set(media.map((item) => item.value));

                        setMedia([
                            ...media,
                            ...items
                                .filter((item) => !known.has(item.id))
                                .map(fromLibrary),
                        ]);
                        setPicking(false);
                    }}
                    title={`Media for row ${row.row_no}`}
                />
            )}
        </>
    );
}
