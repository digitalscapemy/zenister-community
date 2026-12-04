import type { MediaKind, MediaLimits } from '@/types';

export const KIND_LABEL: Record<MediaKind, string> = {
    image: 'Image',
    gif: 'GIF',
    video: 'Video',
    document: 'Document',
};

export const KIND_PLURAL: Record<MediaKind, string> = {
    image: 'Images',
    gif: 'GIFs',
    video: 'Videos',
    document: 'Documents',
};

export const ALL_KINDS: MediaKind[] = ['image', 'gif', 'video', 'document'];

/** For files the browser gives no type for (it happens with .mov and .webm). */
const TYPE_BY_EXTENSION: Record<string, string> = {
    jpg: 'image/jpeg',
    jpeg: 'image/jpeg',
    png: 'image/png',
    webp: 'image/webp',
    gif: 'image/gif',
    mp4: 'video/mp4',
    m4v: 'video/mp4',
    mov: 'video/quicktime',
    webm: 'video/webm',
    pdf: 'application/pdf',
};

/** "1.4 MB", "820 KB", "2 GB". */
export function formatBytes(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    const units = ['KB', 'MB', 'GB', 'TB'];
    let value = bytes / 1024;
    let unit = 0;

    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit += 1;
    }

    return `${value >= 100 || Number.isInteger(value) ? Math.round(value) : value.toFixed(1)} ${units[unit]}`;
}

/** "0:14", "12:05". */
export function formatDuration(ms: number): string {
    const seconds = Math.round(ms / 1000);

    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

/** The type to declare for a file: the browser's, or one read from the extension. */
export function contentTypeOf(file: File): string {
    if (file.type) {
        return file.type.toLowerCase();
    }

    const extension = file.name.split('.').pop()?.toLowerCase() ?? '';

    return TYPE_BY_EXTENSION[extension] ?? '';
}

export function kindOf(
    contentType: string,
    limits: MediaLimits,
): MediaKind | null {
    return (
        ALL_KINDS.find((kind) =>
            limits[kind]?.content_types.includes(contentType),
        ) ?? null
    );
}

/** What the file input's `accept` attribute should be for the given kinds. */
export function acceptAttribute(
    kinds: MediaKind[],
    limits: MediaLimits | null,
): string | undefined {
    if (!limits) {
        return undefined;
    }

    return kinds.flatMap((kind) => limits[kind]?.content_types ?? []).join(',');
}

/** "images, GIFs, videos or documents", for the given kinds. */
export function describeKinds(kinds: MediaKind[]): string {
    const names = kinds.map((kind) =>
        kind === 'gif' ? KIND_PLURAL[kind] : KIND_PLURAL[kind].toLowerCase(),
    );

    if (names.length <= 1) {
        return names[0] ?? 'files';
    }

    return `${names.slice(0, -1).join(', ')} or ${names[names.length - 1]}`;
}

/**
 * Why a file cannot be uploaded, checked before anything is sent. The
 * server checks again from the file's real bytes.
 */
export function refusalFor(
    file: File,
    accept: MediaKind[],
    limits: MediaLimits,
): string | null {
    const kind = kindOf(contentTypeOf(file), limits);

    if (kind === null) {
        return 'This file type is not supported.';
    }

    if (!accept.includes(kind)) {
        return `Only ${describeKinds(accept)} can be added here.`;
    }

    if (file.size > limits[kind].max_bytes) {
        return `${KIND_LABEL[kind]} files can be up to ${formatBytes(limits[kind].max_bytes)}.`;
    }

    if (file.size === 0) {
        return 'This file is empty.';
    }

    return null;
}
