import { workspaceHeaders } from '@/lib/workspace';
import MediaController from '@/actions/App/Http/Controllers/Media/MediaController';
import type {
    MediaItem,
    MediaKind,
    MediaPage,
    MediaUploadSession,
} from '@/types';

/** A request the server refused, with a sentence fit to show the person. */
export class MediaRequestError extends Error {
    constructor(
        message: string,
        readonly status: number,
        /** `plan_limit_reached`, `resource_in_use`, `invalid_state`, ... when the server names one. */
        readonly code: string | null = null,
    ) {
        super(message);
        this.name = 'MediaRequestError';
    }
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function messageFor(status: number, body: unknown): string {
    if (body && typeof body === 'object') {
        const data = body as {
            errors?: Record<string, string[]>;
            detail?: string;
            message?: string;
        };
        const first = data.errors && Object.values(data.errors)[0]?.[0];

        if (first) {
            return first;
        }

        if (data.detail) {
            return data.detail;
        }

        // 503 carries a sentence from the server (storage refused the upload).
        if (status !== 403 && (status < 500 || status === 503) && data.message) {
            return data.message;
        }
    }

    if (status === 403) {
        return 'You do not have permission to do this.';
    }

    if (status === 419) {
        return 'Your session has expired. Reload the page and try again.';
    }

    return 'Something went wrong. Try again.';
}

async function request<T>(
    route: { url: string; method: string },
    body?: unknown,
    signal?: AbortSignal,
): Promise<T> {
    const response = await fetch(route.url, {
        method: route.method.toUpperCase(),
        credentials: 'same-origin',
        signal,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
            ...workspaceHeaders(),
            ...(body === undefined
                ? {}
                : { 'Content-Type': 'application/json' }),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    });

    const data: unknown =
        response.status === 204
            ? null
            : await response.json().catch(() => null);

    if (!response.ok) {
        const code =
            data && typeof data === 'object' && 'code' in data
                ? String((data as { code: unknown }).code)
                : null;

        throw new MediaRequestError(
            messageFor(response.status, data),
            response.status,
            code,
        );
    }

    return data as T;
}

export type MediaListQuery = {
    search?: string;
    kinds?: MediaKind[];
    cursor?: string | null;
    limit?: number;
};

/** One page of the workspace's library, newest first. */
export function listMedia(
    workspace: string,
    query: MediaListQuery = {},
    signal?: AbortSignal,
): Promise<MediaPage> {
    return request(
        MediaController.index({
            query: {
                search: query.search || undefined,
                kind: query.kinds?.length ? query.kinds : undefined,
                cursor: query.cursor || undefined,
                limit: query.limit ?? 24,
            },
        }),
        undefined,
        signal,
    );
}

export function getMedia(
    workspace: string,
    id: string,
    signal?: AbortSignal,
): Promise<MediaItem> {
    return request(
        MediaController.show({ media: id }),
        undefined,
        signal,
    );
}

export function updateAltText(
    workspace: string,
    id: string,
    altText: string,
): Promise<MediaItem> {
    return request(
        MediaController.update({ media: id }),
        { alt_text: altText },
    );
}

export function deleteMedia(workspace: string, id: string): Promise<null> {
    return request(
        MediaController.destroy({ media: id }),
    );
}

/** PUT one part of a file to its signed address; resolves with the part's ETag. */
function putPart(
    url: string,
    blob: Blob,
    onProgress: (sent: number) => void,
    signal: AbortSignal,
): Promise<string> {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        const abort = () => xhr.abort();

        xhr.open('PUT', url);
        xhr.upload.onprogress = (event) => onProgress(event.loaded);
        xhr.onload = () => {
            signal.removeEventListener('abort', abort);

            const etag = xhr.getResponseHeader('ETag');

            if (xhr.status >= 200 && xhr.status < 300 && etag) {
                onProgress(blob.size);
                resolve(etag);

                return;
            }

            let body: unknown = null;

            try {
                body = JSON.parse(xhr.responseText);
            } catch {
                // Storage answers with XML or nothing; the status is enough.
            }

            reject(
                new MediaRequestError(
                    xhr.status === 403
                        ? 'This upload took too long and has expired. Try again.'
                        : messageFor(xhr.status, body),
                    xhr.status,
                ),
            );
        };
        xhr.onerror = () => {
            signal.removeEventListener('abort', abort);
            reject(
                new MediaRequestError(
                    'The connection was lost while uploading. Try again.',
                    0,
                ),
            );
        };
        xhr.onabort = () => {
            signal.removeEventListener('abort', abort);
            reject(new DOMException('Upload cancelled', 'AbortError'));
        };

        signal.addEventListener('abort', abort);
        xhr.send(blob);
    });
}

const wait = (ms: number, signal: AbortSignal) =>
    new Promise<void>((resolve, reject) => {
        const timer = window.setTimeout(resolve, ms);

        signal.addEventListener(
            'abort',
            () => {
                window.clearTimeout(timer);
                reject(new DOMException('Upload cancelled', 'AbortError'));
            },
            { once: true },
        );
    });

/**
 * Upload one file: open a session, send the parts straight to storage,
 * complete, and wait until the file has been checked. Resolves with the
 * media item, which is `ready` or `failed` (see `error`).
 *
 * Aborting the signal stops the upload and gives its space back.
 */
export async function uploadFile(
    workspace: string,
    file: File,
    contentType: string,
    onProgress: (fraction: number) => void,
    signal: AbortSignal,
): Promise<MediaItem> {
    const session = await request<MediaUploadSession>(
        MediaController.store(),
        {
            filename: file.name,
            content_type: contentType,
            size_bytes: file.size,
        },
        signal,
    );

    try {
        const { part_size_bytes: partSize, parts } = session.upload;
        const done: { part_number: number; etag: string }[] = [];
        let sent = 0;

        for (const part of parts) {
            const start = (part.part_number - 1) * partSize;
            const blob = file.slice(start, start + partSize);

            const etag = await putPart(
                part.url,
                blob,
                (loaded) =>
                    onProgress(Math.min(1, (sent + loaded) / file.size)),
                signal,
            );

            sent += blob.size;
            done.push({ part_number: part.part_number, etag });
        }

        let media = await request<MediaItem>(
            MediaController.complete({
                media: session.id,
            }),
            { parts: done },
            signal,
        );

        // Processing on the queue: ask until it is done.
        while (media.status === 'processing') {
            await wait(1500, signal);
            media = await getMedia(workspace, session.id, signal);
        }

        return media;
    } catch (error) {
        // Whatever went wrong, do not leave the session holding storage.
        void deleteMedia(workspace, session.id).catch(() => undefined);

        throw error;
    }
}
