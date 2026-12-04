import { useCallback, useEffect, useRef, useState } from 'react';
import { uploadFile } from '@/features/media/api';
import { contentTypeOf, refusalFor } from '@/features/media/format';
import type { MediaItem, MediaKind, MediaLimits } from '@/types';

/** One file on its way into the library. */
export type Upload = {
    /** Local ID; not the media ID. */
    id: string;
    name: string;
    size: number;
    /** A local preview for images, while the file uploads. */
    previewUrl: string | null;
    /** 0 to 1 while `uploading`. */
    progress: number;
    status: 'uploading' | 'processing' | 'failed';
    /** Why it failed, in words for the person. */
    error: string | null;
};

type Options = {
    workspace: string;
    /** Kinds that may be added here. */
    accept: MediaKind[];
    /** From the library response; uploads wait for nothing, but without limits nothing is pre-checked. */
    limits: MediaLimits | null;
    /** Called once per file that made it into the library. */
    onUploaded: (media: MediaItem) => void;
    /** How many files upload at the same time. */
    concurrency?: number;
};

let counter = 0;

/**
 * Upload files to the workspace library, a few at a time, with progress.
 * A finished upload leaves the list and is handed to `onUploaded`; a failed
 * one stays, with its reason, until it is dismissed.
 */
export function useMediaUpload({
    workspace,
    accept,
    limits,
    onUploaded,
    concurrency = 3,
}: Options) {
    const [uploads, setUploads] = useState<Upload[]>([]);

    const queue = useRef<{ id: string; file: File }[]>([]);
    const active = useRef(0);
    const controllers = useRef(new Map<string, AbortController>());
    const previews = useRef(new Map<string, string>());
    const latest = useRef({ workspace, onUploaded });

    useEffect(() => {
        latest.current = { workspace, onUploaded };
    });

    const patch = useCallback((id: string, changes: Partial<Upload>) => {
        setUploads((current) =>
            current.map((upload) =>
                upload.id === id ? { ...upload, ...changes } : upload,
            ),
        );
    }, []);

    const forget = useCallback((id: string) => {
        const preview = previews.current.get(id);

        if (preview) {
            URL.revokeObjectURL(preview);
            previews.current.delete(id);
        }

        controllers.current.delete(id);
        setUploads((current) => current.filter((upload) => upload.id !== id));
    }, []);

    const pump = useCallback(() => {
        while (active.current < concurrency && queue.current.length > 0) {
            const next = queue.current.shift();

            if (!next) {
                return;
            }

            const controller = new AbortController();
            controllers.current.set(next.id, controller);
            active.current += 1;

            uploadFile(
                latest.current.workspace,
                next.file,
                contentTypeOf(next.file),
                (fraction) =>
                    patch(next.id, {
                        progress: fraction,
                        status: fraction >= 1 ? 'processing' : 'uploading',
                    }),
                controller.signal,
            )
                .then((media) => {
                    if (media.status === 'ready') {
                        forget(next.id);
                        latest.current.onUploaded(media);

                        return;
                    }

                    patch(next.id, {
                        status: 'failed',
                        error:
                            media.error?.message ??
                            'This file could not be processed.',
                    });
                })
                .catch((error: unknown) => {
                    if (
                        error instanceof DOMException &&
                        error.name === 'AbortError'
                    ) {
                        forget(next.id);

                        return;
                    }

                    patch(next.id, {
                        status: 'failed',
                        error:
                            error instanceof Error
                                ? error.message
                                : 'Something went wrong. Try again.',
                    });
                })
                .finally(() => {
                    controllers.current.delete(next.id);
                    active.current -= 1;
                    pump();
                });
        }
    }, [concurrency, forget, patch]);

    /** Queue files for upload. Files that cannot be uploaded show up as failed, with the reason. */
    const add = useCallback(
        (files: File[]) => {
            const added: Upload[] = [];

            for (const file of files) {
                counter += 1;

                const id = `upload-${counter}`;
                const refusal = limits
                    ? refusalFor(file, accept, limits)
                    : null;
                let previewUrl: string | null = null;

                if (!refusal && file.type.startsWith('image/')) {
                    previewUrl = URL.createObjectURL(file);
                    previews.current.set(id, previewUrl);
                }

                added.push({
                    id,
                    name: file.name,
                    size: file.size,
                    previewUrl,
                    progress: 0,
                    status: refusal ? 'failed' : 'uploading',
                    error: refusal,
                });

                if (!refusal) {
                    queue.current.push({ id, file });
                }
            }

            setUploads((current) => [...added, ...current]);
            pump();
        },
        [accept, limits, pump],
    );

    /** Stop an upload that is running, or clear one that failed. */
    const dismiss = useCallback(
        (id: string) => {
            queue.current = queue.current.filter((item) => item.id !== id);

            const controller = controllers.current.get(id);

            if (controller) {
                // The upload's own handler removes it from the list.
                controller.abort();

                return;
            }

            forget(id);
        },
        [forget],
    );

    // Leaving the screen stops what is still running.
    useEffect(() => {
        const running = controllers.current;
        const urls = previews.current;

        return () => {
            queue.current = [];
            running.forEach((controller) => controller.abort());
            urls.forEach((url) => URL.revokeObjectURL(url));
        };
    }, []);

    return {
        uploads,
        add,
        dismiss,
        busy: uploads.some((upload) => upload.status !== 'failed'),
    };
}
