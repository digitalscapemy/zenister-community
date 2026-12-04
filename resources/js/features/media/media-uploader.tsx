import { CircleAlert, CloudUpload, X } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useId, useRef, useState } from 'react';
import type { DragEvent, ReactNode } from 'react';
import { Spinner } from '@/components/ui/spinner';
import {
    ALL_KINDS,
    acceptAttribute,
    describeKinds,
    formatBytes,
} from '@/features/media/format';
import { useMediaUpload } from '@/features/media/use-media-upload';
import type { Upload } from '@/features/media/use-media-upload';
import { ease, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { MediaItem, MediaKind, MediaLimits } from '@/types';

/** True while files are dragged over the element the returned handlers are spread on. */
export function useFileDrop(onFiles: (files: File[]) => void, enabled = true) {
    const [dragging, setDragging] = useState(false);
    const depth = useRef(0);

    const hasFiles = (event: DragEvent) =>
        Array.from(event.dataTransfer.types).includes('Files');

    const handlers = {
        onDragEnter: (event: DragEvent) => {
            if (!enabled || !hasFiles(event)) {
                return;
            }

            event.preventDefault();
            depth.current += 1;
            setDragging(true);
        },
        onDragOver: (event: DragEvent) => {
            if (enabled && hasFiles(event)) {
                event.preventDefault();
                event.dataTransfer.dropEffect = 'copy';
            }
        },
        onDragLeave: (event: DragEvent) => {
            if (!enabled || !hasFiles(event)) {
                return;
            }

            depth.current = Math.max(0, depth.current - 1);

            if (depth.current === 0) {
                setDragging(false);
            }
        },
        onDrop: (event: DragEvent) => {
            if (!enabled || !hasFiles(event)) {
                return;
            }

            event.preventDefault();
            depth.current = 0;
            setDragging(false);
            onFiles(Array.from(event.dataTransfer.files));
        },
    };

    return { dragging, handlers };
}

type DropzoneProps = {
    onFiles: (files: File[]) => void;
    accept: MediaKind[];
    limits: MediaLimits | null;
    multiple?: boolean;
    disabled?: boolean;
    /** A single line instead of the tall drop area. */
    compact?: boolean;
    className?: string;
    children?: ReactNode;
};

/** Where files come in: drop them on it, or click to browse. */
export function MediaDropzone({
    onFiles,
    accept,
    limits,
    multiple = true,
    disabled = false,
    compact = false,
    className,
    children,
}: DropzoneProps) {
    const inputId = useId();
    const { dragging, handlers } = useFileDrop(onFiles, !disabled);
    const largest = limits
        ? Math.max(...accept.map((kind) => limits[kind]?.max_bytes ?? 0))
        : 0;

    return (
        <motion.label
            htmlFor={inputId}
            {...handlers}
            animate={{ scale: dragging ? 1.01 : 1 }}
            transition={spring}
            data-test="media-dropzone"
            data-dragging={dragging}
            className={cn(
                'group relative flex cursor-pointer items-center gap-4 rounded-[20px] border-2 border-dashed border-white/15 bg-panel-2/60 text-left transition-colors focus-within:border-foreground hover:border-(--c)/70 hover:bg-panel-2',
                compact ? 'px-4 py-3' : 'flex-col px-6 py-10 text-center',
                dragging && 'border-(--c) bg-(--c)/10',
                disabled && 'pointer-events-none opacity-50',
                className,
            )}
        >
            <input
                id={inputId}
                type="file"
                className="sr-only"
                multiple={multiple}
                disabled={disabled}
                accept={acceptAttribute(accept, limits)}
                data-test="media-file-input"
                onChange={(event) => {
                    onFiles(Array.from(event.target.files ?? []));
                    // So the same file can be picked again.
                    event.target.value = '';
                }}
            />
            <span
                className={cn(
                    'grid shrink-0 place-items-center rounded-full bg-(--c)/15 text-(--c) transition-transform group-hover:scale-105',
                    compact ? 'size-10' : 'size-14',
                )}
            >
                <CloudUpload className={compact ? 'size-5' : 'size-7'} />
            </span>
            <span className="min-w-0">
                <b
                    className={cn(
                        'block font-semibold',
                        compact ? 'text-[15px]' : 'text-lg',
                    )}
                >
                    {children ??
                        (dragging
                            ? 'Drop to upload'
                            : 'Drop files here, or browse')}
                </b>
                <span className="block text-[13px] text-muted-foreground">
                    {describeKinds(accept).replace(/^./, (letter) =>
                        letter.toUpperCase(),
                    )}
                    {largest > 0 && `, up to ${formatBytes(largest)}`}
                </span>
            </span>
        </motion.label>
    );
}

type UploadListProps = {
    uploads: Upload[];
    onDismiss: (id: string) => void;
    className?: string;
};

/** The files on their way in: a progress bar each, and the reason when one fails. */
export function MediaUploadList({
    uploads,
    onDismiss,
    className,
}: UploadListProps) {
    return (
        <ul className={cn('grid gap-2', className)} aria-live="polite">
            <AnimatePresence initial={false}>
                {uploads.map((upload) => (
                    <motion.li
                        key={upload.id}
                        layout
                        initial={{ opacity: 0, y: -8 }}
                        animate={{ opacity: 1, y: 0 }}
                        exit={{ opacity: 0, scale: 0.97 }}
                        transition={ease}
                        data-test="media-upload"
                        data-status={upload.status}
                        className={cn(
                            'relative flex items-center gap-3 overflow-hidden rounded-2xl border bg-panel-2 p-2.5 pr-2',
                            upload.status === 'failed'
                                ? 'border-bad/50'
                                : 'border-white/10',
                        )}
                    >
                        <span className="grid size-11 shrink-0 place-items-center overflow-hidden rounded-xl bg-white/5">
                            {upload.status === 'failed' ? (
                                <CircleAlert className="size-5 text-bad" />
                            ) : upload.previewUrl ? (
                                <img
                                    src={upload.previewUrl}
                                    alt=""
                                    className="size-full object-cover"
                                />
                            ) : (
                                <Spinner className="size-5 text-muted-foreground" />
                            )}
                        </span>
                        <span className="min-w-0 flex-1">
                            <b className="block truncate text-sm font-semibold">
                                {upload.name}
                            </b>
                            {upload.status === 'failed' ? (
                                <span
                                    role="alert"
                                    className="block text-[13px] font-medium text-bad"
                                >
                                    {upload.error}
                                </span>
                            ) : (
                                <span className="block text-[13px] text-muted-foreground">
                                    {upload.status === 'processing'
                                        ? 'Checking the file…'
                                        : `${Math.round(upload.progress * 100)}% of ${formatBytes(upload.size)}`}
                                </span>
                            )}
                        </span>
                        <button
                            type="button"
                            onClick={() => onDismiss(upload.id)}
                            aria-label={
                                upload.status === 'failed'
                                    ? `Dismiss ${upload.name}`
                                    : `Cancel uploading ${upload.name}`
                            }
                            className="grid size-10 shrink-0 place-items-center rounded-full text-muted-foreground outline-none hover:bg-white/5 hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                        >
                            <X className="size-4" />
                        </button>
                        {upload.status !== 'failed' && (
                            <motion.span
                                aria-hidden
                                className="absolute inset-x-0 bottom-0 h-[3px] origin-left bg-(--c)"
                                initial={{ scaleX: 0 }}
                                animate={{
                                    scaleX:
                                        upload.status === 'processing'
                                            ? 1
                                            : upload.progress,
                                }}
                                transition={ease}
                            />
                        )}
                    </motion.li>
                ))}
            </AnimatePresence>
        </ul>
    );
}

type UploaderProps = {
    /** Workspace slug the files go to. */
    workspace: string;
    /** Called once per file that made it into the library. */
    onUploaded: (media: MediaItem) => void;
    /** Kinds that may be added here. Default: all four. */
    accept?: MediaKind[];
    /** `limits` from the library response. Without it nothing is checked before sending. */
    limits?: MediaLimits | null;
    multiple?: boolean;
    compact?: boolean;
    disabled?: boolean;
    className?: string;
};

/**
 * Drop area and progress list in one: upload files to the workspace
 * library without opening the picker (a composer's media tray).
 */
export function MediaUploader({
    workspace,
    onUploaded,
    accept = ALL_KINDS,
    limits = null,
    multiple = true,
    compact = false,
    disabled = false,
    className,
}: UploaderProps) {
    const { uploads, add, dismiss } = useMediaUpload({
        workspace,
        accept,
        limits,
        onUploaded,
    });

    return (
        <div className={cn('grid gap-3', className)}>
            <MediaDropzone
                onFiles={add}
                accept={accept}
                limits={limits}
                multiple={multiple}
                compact={compact}
                disabled={disabled}
            />
            {uploads.length > 0 && (
                <MediaUploadList uploads={uploads} onDismiss={dismiss} />
            )}
        </div>
    );
}
