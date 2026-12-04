import { usePage } from '@inertiajs/react';
import { CloudUpload, Search, SearchX } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useState } from 'react';
import type { CSSProperties } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { FieldError, ZenInput } from '@/components/zen/form';
import { listMedia } from '@/features/media/api';
import {
    ALL_KINDS,
    KIND_PLURAL,
    describeKinds,
    formatBytes,
} from '@/features/media/format';
import { MediaDetails } from '@/features/media/media-details';
import { MediaPreview, MediaTile } from '@/features/media/media-tile';
import {
    MediaDropzone,
    MediaUploadList,
    useFileDrop,
} from '@/features/media/media-uploader';
import { useMediaUpload } from '@/features/media/use-media-upload';
import { useCan } from '@/hooks/use-can';
import { ease, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { MediaItem, MediaKind, MediaLimits, MediaUsage } from '@/types';

export type MediaPickerProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Called with the picked files, in the order they were picked, when the person confirms. */
    onSelect: (media: MediaItem[]) => void;
    /** Kinds that may be picked and uploaded here. Default: all four. */
    accept?: MediaKind[];
    /** Most files that may be picked. Default: no limit. `1` makes a click replace the pick. */
    max?: number;
    /** Files that start out picked, for example what the post already holds. */
    initialSelection?: MediaItem[];
    /** Workspace slug. Default: the current workspace. */
    workspace?: string;
    title?: string;
    /** Label of the confirm button. Default: "Add 2 files". */
    confirmLabel?: (count: number) => string;
};

type Library = {
    /** The search and filter these items answer. */
    key: string;
    items: MediaItem[];
    nextCursor: string | null;
    error: string | null;
};

const messageOf = (reason: unknown, fallback: string) =>
    reason instanceof Error ? reason.message : fallback;

/** The kinds to ask the server for: the chosen one, or what this picker accepts (none = everything). */
function kindsFor(kind: MediaKind | 'all', acceptKey: string): MediaKind[] {
    if (kind !== 'all') {
        return [kind];
    }

    const allowed = acceptKey.split(',') as MediaKind[];

    return allowed.length === ALL_KINDS.length ? [] : allowed;
}

/**
 * The workspace media library in a dialog: browse, search, upload by drop
 * or browse, edit alt text, delete, and pick one or more files.
 *
 *     <MediaPicker open={open} onOpenChange={setOpen} accept={['image', 'gif']} max={4}
 *         onSelect={(media) => attach(media)} />
 */
export function MediaPicker(props: MediaPickerProps) {
    const { currentTeam } = usePage().props;
    const workspace = props.workspace ?? currentTeam?.slug;

    return (
        <Dialog open={props.open} onOpenChange={props.onOpenChange}>
            <DialogContent
                data-test="media-picker"
                style={{ '--c': 'var(--color-plan)' } as CSSProperties}
                className="flex h-[min(800px,calc(100dvh-2rem))] flex-col gap-0 overflow-hidden p-0 sm:max-w-5xl sm:p-0"
            >
                {props.open && workspace && (
                    <PickerBody {...props} workspace={workspace} />
                )}
            </DialogContent>
        </Dialog>
    );
}

function PickerBody({
    onOpenChange,
    onSelect,
    accept = ALL_KINDS,
    max,
    initialSelection = [],
    workspace,
    title = 'Media library',
    confirmLabel,
}: MediaPickerProps & { workspace: string }) {
    const can = useCan();
    const canUpload = can('media:upload');

    const [search, setSearch] = useState('');
    const [query, setQuery] = useState('');
    const [kind, setKind] = useState<MediaKind | 'all'>('all');
    const [library, setLibrary] = useState<Library | null>(null);
    const [usage, setUsage] = useState<MediaUsage | null>(null);
    const [limits, setLimits] = useState<MediaLimits | null>(null);
    const [loadingMore, setLoadingMore] = useState(false);
    const [selected, setSelected] = useState<MediaItem[]>(initialSelection);
    const [detailId, setDetailId] = useState<string | null>(null);

    const acceptKey = accept.join(',');
    const key = `${query}|${kind}`;
    const loading = library?.key !== key;
    const items = library?.key === key ? library.items : [];
    const full = max !== undefined && max > 1 && selected.length >= max;

    // Search as the person types, without a request per keystroke.
    useEffect(() => {
        const timer = window.setTimeout(() => setQuery(search.trim()), 250);

        return () => window.clearTimeout(timer);
    }, [search]);

    useEffect(() => {
        const controller = new AbortController();
        listMedia(
            workspace,
            { search: query, kinds: kindsFor(kind, acceptKey) },
            controller.signal,
        )
            .then((page) => {
                setLibrary({
                    key,
                    items: page.data,
                    nextCursor: page.next_cursor,
                    error: null,
                });
                setUsage(page.usage);
                setLimits(page.limits);
            })
            .catch((reason: unknown) => {
                if (controller.signal.aborted) {
                    return;
                }

                setLibrary({
                    key,
                    items: [],
                    nextCursor: null,
                    error: messageOf(
                        reason,
                        'The library could not be loaded.',
                    ),
                });
            });

        return () => controller.abort();
    }, [workspace, query, kind, key, acceptKey]);

    const toggle = (media: MediaItem) => {
        setSelected((current) => {
            if (current.some((item) => item.id === media.id)) {
                return current.filter((item) => item.id !== media.id);
            }

            if (max === 1) {
                return [media];
            }

            if (max !== undefined && current.length >= max) {
                return current;
            }

            return [...current, media];
        });
    };

    const { uploads, add, dismiss, busy } = useMediaUpload({
        workspace,
        accept,
        limits,
        onUploaded: (media) => {
            setLibrary((current) =>
                current === null
                    ? current
                    : { ...current, items: [media, ...current.items] },
            );
            setUsage((current) =>
                current === null
                    ? current
                    : { ...current, used: current.used + media.size_bytes },
            );

            // What you just uploaded is what you meant to pick.
            toggle(media);
        },
    });

    const { dragging, handlers } = useFileDrop(add, canUpload);

    const loadMore = () => {
        if (!library?.nextCursor || loadingMore) {
            return;
        }

        setLoadingMore(true);

        listMedia(workspace, {
            search: query,
            kinds: kindsFor(kind, acceptKey),
            cursor: library.nextCursor,
        })
            .then((page) =>
                setLibrary((current) =>
                    current?.key === key
                        ? {
                              ...current,
                              // An upload may have put an item of the next page at the top already.
                              items: [
                                  ...current.items,
                                  ...page.data.filter(
                                      (item) =>
                                          !current.items.some(
                                              (existing) =>
                                                  existing.id === item.id,
                                          ),
                                  ),
                              ],
                              nextCursor: page.next_cursor,
                          }
                        : current,
                ),
            )
            .catch((reason: unknown) =>
                setLibrary((current) =>
                    current === null
                        ? current
                        : {
                              ...current,
                              error: messageOf(
                                  reason,
                                  'More files could not be loaded.',
                              ),
                          },
                ),
            )
            .finally(() => setLoadingMore(false));
    };

    const replace = (media: MediaItem) => {
        const swap = (item: MediaItem) => (item.id === media.id ? media : item);

        setLibrary((current) =>
            current === null
                ? current
                : { ...current, items: current.items.map(swap) },
        );
        setSelected((current) => current.map(swap));
    };

    const remove = (media: MediaItem) => {
        const keep = (item: MediaItem) => item.id !== media.id;

        setLibrary((current) =>
            current === null
                ? current
                : { ...current, items: current.items.filter(keep) },
        );
        setSelected((current) => current.filter(keep));
        setUsage((current) =>
            current === null
                ? current
                : {
                      ...current,
                      used: Math.max(0, current.used - media.size_bytes),
                  },
        );
        setDetailId(null);
    };

    const detail =
        detailId === null
            ? null
            : (items.find((item) => item.id === detailId) ??
              selected.find((item) => item.id === detailId) ??
              null);

    const filtering = query !== '' || kind !== 'all';
    const empty = !loading && items.length === 0 && !library?.error;
    const usedShare =
        usage && usage.allowed ? Math.min(1, usage.used / usage.allowed) : null;

    const pickHint =
        max === 1
            ? 'Pick one file.'
            : max !== undefined
              ? `Pick up to ${max} files.`
              : 'Pick the files to add.';

    return (
        <>
            <header className="grid grid-cols-[minmax(0,1fr)] gap-4 border-b border-white/10 p-5 sm:px-7 sm:pt-6">
                <div className="flex flex-wrap items-end justify-between gap-x-6 gap-y-2">
                    <div className="grid min-w-0 gap-1 pr-10">
                        <DialogTitle>{title}</DialogTitle>
                        <DialogDescription>
                            {pickHint}{' '}
                            {canUpload &&
                                'Drop new files anywhere in this window.'}
                        </DialogDescription>
                    </div>
                    {usage && (
                        <div
                            className="grid min-w-[180px] gap-1.5 sm:pr-10"
                            data-test="media-usage"
                        >
                            <span className="font-mono text-xs text-muted-foreground">
                                {formatBytes(usage.used)}
                                {usage.allowed !== null &&
                                    ` of ${formatBytes(usage.allowed)}`}{' '}
                                used
                            </span>
                            {usedShare !== null && (
                                <span className="h-1.5 overflow-hidden rounded-full bg-white/10">
                                    <motion.span
                                        className={cn(
                                            'block h-full origin-left rounded-full',
                                            usedShare >= 0.8
                                                ? 'bg-warn'
                                                : 'bg-(--c)',
                                        )}
                                        initial={{ scaleX: 0 }}
                                        animate={{
                                            scaleX: Math.max(usedShare, 0.01),
                                        }}
                                        transition={spring}
                                    />
                                </span>
                            )}
                        </div>
                    )}
                </div>

                <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <div className="relative sm:w-[280px]">
                        <Search className="pointer-events-none absolute top-1/2 left-4 size-4 -translate-y-1/2 text-muted-foreground" />
                        <ZenInput
                            type="search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Search by name or alt text"
                            aria-label="Search the library"
                            data-test="media-search"
                            className="pl-11"
                        />
                    </div>
                    {accept.length > 1 && (
                        <div
                            role="group"
                            aria-label="Filter by kind"
                            className="-mx-5 flex [scrollbar-width:none] gap-2 overflow-x-auto px-5 sm:mx-0 sm:px-0 [&::-webkit-scrollbar]:hidden"
                        >
                            {(['all', ...accept] as const).map((option) => (
                                <button
                                    key={option}
                                    type="button"
                                    aria-pressed={kind === option}
                                    data-test={`media-kind-${option}`}
                                    onClick={() => setKind(option)}
                                    className={cn(
                                        'h-10 shrink-0 rounded-full border px-4 text-sm font-semibold transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                        kind === option
                                            ? 'border-(--c) bg-(--c) text-primary-foreground'
                                            : 'border-white/10 bg-panel-2 text-muted-foreground hover:text-foreground',
                                    )}
                                >
                                    {option === 'all'
                                        ? 'All'
                                        : KIND_PLURAL[option]}
                                </button>
                            ))}
                        </div>
                    )}
                </div>
            </header>

            <div className="relative flex min-h-0 flex-1" {...handlers}>
                <div className="flex min-w-0 flex-1 flex-col gap-4 overflow-y-auto p-5 sm:px-7">
                    {canUpload && !empty && (
                        <MediaDropzone
                            compact
                            onFiles={add}
                            accept={accept}
                            limits={limits}
                            multiple={max !== 1}
                        />
                    )}

                    {uploads.length > 0 && (
                        <MediaUploadList
                            uploads={uploads}
                            onDismiss={dismiss}
                        />
                    )}

                    <FieldError message={library?.error ?? undefined} />

                    {loading && (
                        <ul
                            aria-label="Loading the library"
                            className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4"
                        >
                            {Array.from({ length: 8 }, (_, index) => (
                                <li
                                    key={index}
                                    className="aspect-square animate-pulse rounded-[18px] bg-panel-2"
                                />
                            ))}
                        </ul>
                    )}

                    {empty && filtering && (
                        <div className="grid flex-1 place-items-center py-10 text-center">
                            <div className="grid justify-items-center gap-2">
                                <SearchX className="size-8 text-muted-foreground" />
                                <b className="text-lg font-semibold">
                                    Nothing matches
                                </b>
                                <p className="max-w-[36ch] text-[15px] text-muted-foreground">
                                    Try another word, or clear the search and
                                    the filter.
                                </p>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    className="mt-2"
                                    onClick={() => {
                                        setSearch('');
                                        setQuery('');
                                        setKind('all');
                                    }}
                                >
                                    Show everything
                                </Button>
                            </div>
                        </div>
                    )}

                    {empty &&
                        !filtering &&
                        uploads.length === 0 &&
                        (canUpload ? (
                            <MediaDropzone
                                onFiles={add}
                                accept={accept}
                                limits={limits}
                                multiple={max !== 1}
                                className="flex-1 justify-center"
                            >
                                Your library is empty. Drop files here, or
                                browse
                            </MediaDropzone>
                        ) : (
                            <div className="grid flex-1 place-items-center py-10 text-center">
                                <p className="max-w-[40ch] text-[15px] text-muted-foreground">
                                    Nothing has been uploaded to this workspace
                                    yet. Your role can look at the library but
                                    not add {describeKinds(accept)}.
                                </p>
                            </div>
                        ))}

                    {!loading && items.length > 0 && (
                        <ul
                            data-test="media-grid"
                            className={cn(
                                'grid grid-cols-2 gap-3 sm:grid-cols-3',
                                detail ? 'lg:grid-cols-3' : 'lg:grid-cols-4',
                            )}
                        >
                            <AnimatePresence mode="popLayout">
                                {items.map((media, index) => (
                                    <MediaTile
                                        key={media.id}
                                        media={media}
                                        index={index}
                                        numbered={max !== 1}
                                        order={
                                            selected.findIndex(
                                                (item) => item.id === media.id,
                                            ) + 1
                                        }
                                        selectable={!full}
                                        onToggle={toggle}
                                        onDetails={(item) =>
                                            setDetailId(item.id)
                                        }
                                    />
                                ))}
                            </AnimatePresence>
                        </ul>
                    )}

                    {!loading && library?.nextCursor && (
                        <Button
                            type="button"
                            variant="secondary"
                            className="self-center"
                            data-test="media-load-more"
                            disabled={loadingMore}
                            onClick={loadMore}
                        >
                            {loadingMore && <Spinner />}
                            Show more
                        </Button>
                    )}
                </div>

                <AnimatePresence>
                    {detail && (
                        <MediaDetails
                            key={detail.id}
                            media={detail}
                            workspace={workspace}
                            onClose={() => setDetailId(null)}
                            onUpdated={replace}
                            onDeleted={remove}
                        />
                    )}
                </AnimatePresence>

                <AnimatePresence>
                    {dragging && (
                        <motion.div
                            initial={{ opacity: 0 }}
                            animate={{ opacity: 1 }}
                            exit={{ opacity: 0 }}
                            transition={ease}
                            className="pointer-events-none absolute inset-2 z-20 grid place-items-center rounded-[20px] border-2 border-dashed border-(--c) bg-panel/90 backdrop-blur-sm"
                        >
                            <div className="grid justify-items-center gap-3 text-center">
                                <span className="grid size-16 place-items-center rounded-full bg-(--c)/15 text-(--c)">
                                    <CloudUpload className="size-8" />
                                </span>
                                <b className="font-display text-2xl font-extrabold tracking-[-0.02em]">
                                    Drop to upload
                                </b>
                            </div>
                        </motion.div>
                    )}
                </AnimatePresence>
            </div>

            <footer className="flex flex-wrap items-center justify-between gap-3 border-t border-white/10 p-4 sm:px-7">
                <div className="flex min-w-0 items-center gap-3">
                    <ul className="flex -space-x-2" aria-hidden>
                        <AnimatePresence initial={false}>
                            {selected.slice(0, 4).map((media) => (
                                <motion.li
                                    key={media.id}
                                    layout
                                    initial={{ scale: 0.5, opacity: 0 }}
                                    animate={{ scale: 1, opacity: 1 }}
                                    exit={{ scale: 0.5, opacity: 0 }}
                                    transition={spring}
                                    className="size-9 overflow-hidden rounded-xl border-2 border-panel bg-panel-2"
                                >
                                    <MediaPreview
                                        media={media}
                                        className="[&_svg]:size-4"
                                    />
                                </motion.li>
                            ))}
                        </AnimatePresence>
                    </ul>
                    <span
                        className="text-sm font-medium text-muted-foreground"
                        data-test="media-selected-count"
                        aria-live="polite"
                    >
                        {selected.length === 0
                            ? 'Nothing picked yet'
                            : `${selected.length}${max !== undefined && max > 1 ? ` of ${max}` : ''} picked`}
                    </span>
                </div>
                <div className="flex flex-1 justify-end gap-2">
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={() => onOpenChange(false)}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="button"
                        data-test="media-confirm"
                        disabled={selected.length === 0 || busy}
                        onClick={() => {
                            onSelect(selected);
                            onOpenChange(false);
                        }}
                    >
                        {busy && <Spinner />}
                        {busy
                            ? 'Uploading…'
                            : confirmLabel
                              ? confirmLabel(selected.length)
                              : selected.length > 1
                                ? `Add ${selected.length} files`
                                : 'Add file'}
                    </Button>
                </div>
            </footer>
        </>
    );
}
