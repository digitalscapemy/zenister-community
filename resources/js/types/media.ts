/** Mirrors `App\Enums\MediaKind`. */
export type MediaKind = 'image' | 'video' | 'gif' | 'document';

/** Mirrors `App\Enums\MediaStatus`. Only `ready` media can go into a post. */
export type MediaStatus = 'awaiting_upload' | 'processing' | 'ready' | 'failed';

/** Why a file was refused. Mirrors `App\Media\MediaFailure`. */
export type MediaErrorCode =
    | 'unsupported_format'
    | 'corrupt_file'
    | 'too_large'
    | 'storage_full'
    | 'no_video_stream'
    | 'processing_failed';

/**
 * A file in the workspace media library, as `GET /{workspace}/media` returns it
 * (`App\Media\MediaPresenter`). Field names follow the public API's Media object.
 */
export type MediaItem = {
    id: string;
    status: MediaStatus;
    kind: MediaKind;
    filename: string;
    /** The file's real type, read from its bytes. */
    content_type: string;
    size_bytes: number;
    /** `null` for documents, and for videos on a server without ffprobe. */
    width: number | null;
    height: number | null;
    duration_ms: number | null;
    alt_text: string | null;
    /** Signed and short-lived (30 minutes). `null` until the media is ready. */
    url: string | null;
    /** Signed and short-lived. For a video it is a poster frame. `null` when there is no thumbnail (documents, videos on a server without ffmpeg). */
    thumbnail_url: string | null;
    error: { code: MediaErrorCode; message: string } | null;
    uploaded_by: { id: number; name: string } | null;
    /** Whether the signed-in member may edit the alt text and delete the file. */
    can_manage: boolean;
    created_at: string | null;
    updated_at: string | null;
};

/** One address the browser PUTs a part of the file to. */
export type MediaUploadPart = {
    part_number: number;
    url: string;
};

/** What `POST /{workspace}/media` returns: the media row plus where to send the bytes. */
export type MediaUploadSession = MediaItem & {
    upload: {
        part_size_bytes: number;
        expires_at: string;
        parts: MediaUploadPart[];
    };
};

/** What may be uploaded, per kind. */
export type MediaLimits = Record<
    MediaKind,
    { max_bytes: number; content_types: string[] }
>;

export type MediaUsage = {
    used: number;
    /** `null` means unlimited. */
    allowed: number | null;
};

/** One page of the library. */
export type MediaPage = {
    data: MediaItem[];
    next_cursor: string | null;
    usage: MediaUsage;
    limits: MediaLimits;
};
