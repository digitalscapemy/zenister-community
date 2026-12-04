import { Head } from '@inertiajs/react';
import { CircleCheck, Clock, FileText, Film, ImageIcon, X } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import type { CSSProperties, ReactNode } from 'react';
import UploadLinkController from '@/actions/App/Http/Controllers/Api/Hosted/UploadLinkController';
import { PillButton } from '@/components/zen/form';
import {
    ALL_KINDS,
    contentTypeOf,
    formatBytes,
    refusalFor,
} from '@/features/media/format';
import {
    MediaDropzone,
    MediaUploadList,
} from '@/features/media/media-uploader';
import type { Upload } from '@/features/media/use-media-upload';
import AuthLayout from '@/layouts/auth-layout';
import { ease, fadeUp } from '@/lib/motion';
import type { MediaKind, MediaLimits, MediaStatus } from '@/types';

/** A file that reached the library through this link (`UploadLinkController::present`). */
type LinkFile = {
    id: string;
    status: MediaStatus;
    kind: MediaKind;
    filename: string;
    size_bytes: number;
    thumbnail_url: string | null;
    error: { code: string; message: string } | null;
};

type UploadSession = LinkFile & {
    upload: {
        part_size_bytes: number;
        parts: { part_number: number; url: string }[];
    };
};

type LinkState = 'open' | 'expired' | 'completed' | 'revoked';

type Props = {
    link: {
        id: string;
        workspace: string;
        state: LinkState;
        maxFiles: number;
        maxTotalBytes: number;
        expiresAt: string;
    };
    files: LinkFile[];
    limits: MediaLimits;
    /** Header the link's token is sent back in. */
    tokenHeader: string;
};

class RequestError extends Error {
    constructor(
        message: string,
        readonly status: number,
        readonly code: string | null = null,
    ) {
        super(message);
    }
}

const cancelled = () => new DOMException('Upload cancelled', 'AbortError');

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** The sentence the server gave, or one that fits the status. */
function messageFor(status: number, body: unknown): string {
    if (body && typeof body === 'object') {
        const data = body as {
            errors?: Record<string, string[]>;
            detail?: string;
        };
        const first = data.errors && Object.values(data.errors)[0]?.[0];

        if (first) {
            return first;
        }

        if (data.detail) {
            return data.detail;
        }
    }

    if (status === 404) {
        return 'This upload link is not valid.';
    }

    if (status === 419) {
        return 'This page has been open for too long. Reload it and try again.';
    }

    if (status === 429) {
        return 'Too many files at once. Wait a moment, then try again.';
    }

    return 'Something went wrong. Try again.';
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
        const done = () => signal.removeEventListener('abort', abort);

        xhr.open('PUT', url);
        xhr.upload.onprogress = (event) => onProgress(event.loaded);
        xhr.onload = () => {
            done();

            const etag = xhr.getResponseHeader('ETag');

            if (xhr.status >= 200 && xhr.status < 300 && etag) {
                onProgress(blob.size);
                resolve(etag);

                return;
            }

            reject(
                new RequestError(
                    xhr.status === 403
                        ? 'This upload took too long and has expired. Try again.'
                        : 'This file could not be sent. Try again.',
                    xhr.status,
                ),
            );
        };
        xhr.onerror = () => {
            done();
            reject(
                new RequestError(
                    'The connection was lost while uploading. Try again.',
                    0,
                ),
            );
        };
        xhr.onabort = () => {
            done();
            reject(cancelled());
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
                reject(cancelled());
            },
            { once: true },
        );
    });

const kindIcon: Record<MediaKind, typeof ImageIcon> = {
    image: ImageIcon,
    gif: ImageIcon,
    video: Film,
    document: FileText,
};

const closedCopy: Record<
    Exclude<LinkState, 'open'>,
    { title: string; body: string }
> = {
    completed: {
        title: 'All done',
        body: 'These files are in the media library. You can close this page.',
    },
    expired: {
        title: 'This link has expired',
        body: 'Ask for a new upload link to add files.',
    },
    revoked: {
        title: 'This link no longer works',
        body: 'Ask for a new upload link to add files.',
    },
};

let counter = 0;

/**
 * The page behind a media upload link: somebody who is not signed in drops
 * files here and they land in one workspace's media library. The link's
 * token (in the address) is the only permission; it is sent back in a
 * header with every request. Files go straight to storage in parts, the
 * same way the app's own uploader sends them.
 */
export default function UploadLink({
    link,
    files,
    limits,
    tokenHeader,
}: Props) {
    const [state, setState] = useState<LinkState>(link.state);
    const [arrived, setArrived] = useState<LinkFile[]>(files);
    const [uploads, setUploads] = useState<Upload[]>([]);
    const [finishing, setFinishing] = useState(false);
    const [notice, setNotice] = useState<string | null>(null);

    const token = useRef('');
    const queue = useRef<{ id: string; file: File }[]>([]);
    const active = useRef(0);
    const controllers = useRef(new Map<string, AbortController>());
    const previews = useRef(new Map<string, string>());
    /** Files taken or on their way, so the link's count is not overrun from this page. */
    const taken = useRef(
        files.filter((file) => file.status !== 'failed').length,
    );

    useEffect(() => {
        token.current =
            new URLSearchParams(window.location.search).get('t') ?? '';
    }, []);

    const call = useCallback(
        async <T,>(
            route: { url: string; method: string },
            body?: unknown,
            signal?: AbortSignal,
        ): Promise<T> => {
            const response = await fetch(route.url, {
                method: route.method.toUpperCase(),
                credentials: 'same-origin',
                signal,
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                    [tokenHeader]: token.current,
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

                throw new RequestError(
                    messageFor(response.status, data),
                    response.status,
                    code,
                );
            }

            return data as T;
        },
        [tokenHeader],
    );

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

    /** One file: open a session, send the parts, complete, wait until it is checked. */
    const send = useCallback(
        async (
            file: File,
            onProgress: (fraction: number) => void,
            signal: AbortSignal,
        ): Promise<LinkFile & { link_state?: LinkState }> => {
            const session = await call<UploadSession>(
                UploadLinkController.store(link.id),
                {
                    filename: file.name,
                    content_type: contentTypeOf(file),
                    size_bytes: file.size,
                },
                signal,
            );
            const target = { link: link.id, media: session.id };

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
                            onProgress(
                                Math.min(1, (sent + loaded) / file.size),
                            ),
                        signal,
                    );

                    sent += blob.size;
                    done.push({ part_number: part.part_number, etag });
                }

                let media = await call<LinkFile & { link_state?: LinkState }>(
                    UploadLinkController.complete(target),
                    { parts: done },
                    signal,
                );
                const linkState = media.link_state;

                // Processing on the queue: ask until it is done.
                while (media.status === 'processing') {
                    await wait(1500, signal);
                    media = await call<LinkFile>(
                        UploadLinkController.showFile(target),
                        undefined,
                        signal,
                    );
                }

                return { ...media, link_state: linkState };
            } catch (error) {
                // Whatever went wrong, do not leave the session holding storage.
                void call(UploadLinkController.destroy(target)).catch(
                    () => undefined,
                );

                throw error;
            }
        },
        [call, link.id],
    );

    const pump = useCallback(() => {
        while (active.current < 2 && queue.current.length > 0) {
            const next = queue.current.shift();

            if (!next) {
                return;
            }

            const controller = new AbortController();
            controllers.current.set(next.id, controller);
            active.current += 1;

            send(
                next.file,
                (fraction) =>
                    patch(next.id, {
                        progress: fraction,
                        status: fraction >= 1 ? 'processing' : 'uploading',
                    }),
                controller.signal,
            )
                .then((media) => {
                    if (media.status !== 'ready') {
                        taken.current -= 1;
                        patch(next.id, {
                            status: 'failed',
                            error:
                                media.error?.message ??
                                'This file could not be processed.',
                        });

                        return;
                    }

                    forget(next.id);
                    setArrived((current) => [...current, media]);

                    if (media.link_state === 'completed') {
                        setState('completed');
                    }
                })
                .catch((error: unknown) => {
                    taken.current -= 1;

                    if (
                        error instanceof DOMException &&
                        error.name === 'AbortError'
                    ) {
                        forget(next.id);

                        return;
                    }

                    // The link itself is closed: say so once, for the whole page.
                    if (error instanceof RequestError && error.status === 410) {
                        setState(
                            error.code === 'upload_link_completed'
                                ? 'completed'
                                : error.code === 'upload_link_expired'
                                  ? 'expired'
                                  : 'revoked',
                        );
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
    }, [forget, patch, send]);

    const add = useCallback(
        (picked: File[]) => {
            setNotice(null);

            const added: Upload[] = [];

            for (const file of picked) {
                counter += 1;

                const id = `upload-${counter}`;
                const refusal =
                    taken.current >= link.maxFiles
                        ? link.maxFiles === 1
                            ? 'This link takes one file.'
                            : `This link takes at most ${link.maxFiles} files.`
                        : refusalFor(file, ALL_KINDS, limits);
                let previewUrl: string | null = null;

                if (!refusal) {
                    taken.current += 1;

                    if (file.type.startsWith('image/')) {
                        previewUrl = URL.createObjectURL(file);
                        previews.current.set(id, previewUrl);
                    }

                    queue.current.push({ id, file });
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
            }

            setUploads((current) => [...added, ...current]);
            pump();
        },
        [limits, link.maxFiles, pump],
    );

    const dismiss = useCallback(
        (id: string) => {
            if (queue.current.some((item) => item.id === id)) {
                queue.current = queue.current.filter((item) => item.id !== id);
                taken.current -= 1;
                forget(id);

                return;
            }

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

    const remove = async (file: LinkFile) => {
        setNotice(null);

        try {
            await call(
                UploadLinkController.destroy({ link: link.id, media: file.id }),
            );
            taken.current -= 1;
            setArrived((current) =>
                current.filter((item) => item.id !== file.id),
            );
        } catch (error) {
            setNotice(
                error instanceof Error
                    ? error.message
                    : 'Something went wrong. Try again.',
            );
        }
    };

    const finish = async () => {
        setFinishing(true);
        setNotice(null);

        try {
            await call(UploadLinkController.done(link.id), {});
            setState('completed');
        } catch (error) {
            setNotice(
                error instanceof Error
                    ? error.message
                    : 'Something went wrong. Try again.',
            );
        } finally {
            setFinishing(false);
        }
    };

    // Leaving the page stops what is still running.
    useEffect(() => {
        const running = controllers.current;
        const urls = previews.current;

        return () => {
            queue.current = [];
            running.forEach((controller) => controller.abort());
            urls.forEach((url) => URL.revokeObjectURL(url));
        };
    }, []);

    const busy = uploads.some((upload) => upload.status !== 'failed');
    const ready = arrived.filter((file) => file.status === 'ready');
    const left = Math.max(0, link.maxFiles - ready.length);
    const open = state === 'open';

    return (
        <div
            className="flex flex-col gap-5"
            style={{ '--c': 'var(--color-primary)' } as CSSProperties}
        >
            <Head title={`Add files to ${link.workspace}`}>
                <meta name="robots" content="noindex, nofollow" />
            </Head>

            <motion.div variants={fadeUp} className="flex flex-col gap-2">
                <p className="font-display text-[26px] leading-tight font-extrabold tracking-[-0.02em] text-balance">
                    Add files to{' '}
                    <span className="text-primary">{link.workspace}</span>
                </p>
                {open && (
                    <p className="flex items-center gap-1.5 text-sm text-muted-foreground">
                        <Clock className="size-4 shrink-0" />
                        <span>
                            {link.maxFiles === 1
                                ? 'One file'
                                : `Up to ${link.maxFiles} files`}
                            , {formatBytes(link.maxTotalBytes)} in all. Open
                            until{' '}
                            {new Date(link.expiresAt).toLocaleTimeString([], {
                                hour: '2-digit',
                                minute: '2-digit',
                            })}
                            .
                        </span>
                    </p>
                )}
            </motion.div>

            {!open && (
                <motion.div
                    variants={fadeUp}
                    role="status"
                    data-test="upload-link-closed"
                    className="flex items-start gap-3 rounded-2xl border border-white/10 bg-panel-2 px-4 py-4"
                >
                    <CircleCheck
                        className={
                            state === 'completed'
                                ? 'mt-0.5 size-5 shrink-0 text-ok'
                                : 'mt-0.5 size-5 shrink-0 text-muted-foreground'
                        }
                    />
                    <span>
                        <b className="block text-[15px] font-semibold">
                            {closedCopy[state].title}
                        </b>
                        <span className="block text-sm text-muted-foreground">
                            {closedCopy[state].body}
                        </span>
                    </span>
                </motion.div>
            )}

            {open && left > 0 && (
                <motion.div variants={fadeUp}>
                    <MediaDropzone
                        onFiles={add}
                        accept={ALL_KINDS}
                        limits={limits}
                        multiple={link.maxFiles > 1}
                    />
                </motion.div>
            )}

            {uploads.length > 0 && (
                <MediaUploadList uploads={uploads} onDismiss={dismiss} />
            )}

            {arrived.length > 0 && (
                <ul className="grid gap-2" aria-label="Uploaded files">
                    <AnimatePresence initial={false}>
                        {arrived.map((file) => (
                            <ArrivedFile
                                key={file.id}
                                file={file}
                                onRemove={
                                    open ? () => void remove(file) : undefined
                                }
                            />
                        ))}
                    </AnimatePresence>
                </ul>
            )}

            {notice && (
                <p role="alert" className="text-sm font-medium text-bad">
                    {notice}
                </p>
            )}

            {open && (
                <motion.div variants={fadeUp} className="flex flex-col gap-2">
                    <PillButton
                        type="button"
                        data-test="upload-link-done"
                        disabled={busy || finishing || ready.length === 0}
                        onClick={() => void finish()}
                    >
                        {busy ? 'Uploading…' : 'Done'}
                    </PillButton>
                    <p className="text-center text-[13px] text-muted-foreground">
                        Done closes this link. Whoever sent it to you is told
                        which files arrived.
                    </p>
                </motion.div>
            )}
        </div>
    );
}

function ArrivedFile({
    file,
    onRemove,
}: {
    file: LinkFile;
    onRemove?: () => void;
}) {
    const Icon = kindIcon[file.kind] ?? FileText;

    return (
        <motion.li
            layout
            initial={{ opacity: 0, y: -8 }}
            animate={{ opacity: 1, y: 0 }}
            exit={{ opacity: 0, scale: 0.97 }}
            transition={ease}
            data-test="upload-link-file"
            className="flex items-center gap-3 rounded-2xl border border-white/10 bg-panel-2 p-2.5 pr-2"
        >
            <span className="grid size-11 shrink-0 place-items-center overflow-hidden rounded-xl bg-white/5">
                {file.thumbnail_url ? (
                    <img
                        src={file.thumbnail_url}
                        alt=""
                        className="size-full object-cover"
                    />
                ) : (
                    <Icon className="size-5 text-muted-foreground" />
                )}
            </span>
            <span className="min-w-0 flex-1">
                <b className="block truncate text-sm font-semibold">
                    {file.filename}
                </b>
                <span className="flex items-center gap-1.5 text-[13px] text-muted-foreground">
                    <CircleCheck className="size-3.5 text-ok" />
                    In the library · {formatBytes(file.size_bytes)}
                </span>
            </span>
            {onRemove && (
                <button
                    type="button"
                    onClick={onRemove}
                    aria-label={`Remove ${file.filename}`}
                    className="grid size-10 shrink-0 place-items-center rounded-full text-muted-foreground outline-none hover:bg-white/5 hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                >
                    <X className="size-4" />
                </button>
            )}
        </motion.li>
    );
}

// Not an app screen: nobody is signed in. The auth frame, with its own headline.
UploadLink.layout = (page: ReactNode) => (
    <AuthLayout
        title="Drop your files,"
        accent="we take it from there."
        description="This page was opened from a link somebody sent you. What you add here goes into their Zenister media library, ready to be used in a post."
    >
        {page}
    </AuthLayout>
);
