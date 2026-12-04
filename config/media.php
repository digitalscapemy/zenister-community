<?php

$mb = 1024 * 1024;

return [

    /*
    |--------------------------------------------------------------------------
    | Storage
    |--------------------------------------------------------------------------
    |
    | Media lives on the `media` filesystem disk. That disk is the local one
    | from config/filesystems.php until Cloudflare R2 is filled in (.env or
    | /admin, Integrations); then App\Media\MediaStorage points it at R2.
    | Set MEDIA_DRIVER=local to stay on the local disk whatever is saved.
    |
    */

    'disk' => 'media',

    'driver' => env('MEDIA_DRIVER'),

    /*
    |--------------------------------------------------------------------------
    | Uploads
    |--------------------------------------------------------------------------
    |
    | Files go to storage in parts. On R2 (S3 multipart) every part but the
    | last must be at least 5 MB. On the local disk a part is one request
    | to this app, so it is also capped by PHP's post_max_size (8 MB unless
    | php.ini says otherwise). An upload session that is never completed
    | stops accepting parts after `upload_ttl` minutes and is removed after
    | `abandon_after` hours.
    |
    */

    'part_size' => (int) env('MEDIA_PART_SIZE', 8 * $mb),

    'upload_ttl' => 60,

    'abandon_after' => 24,

    /*
    |--------------------------------------------------------------------------
    | Processing
    |--------------------------------------------------------------------------
    |
    | "sync" checks the file and makes its thumbnail inside the completion
    | request. "queue" hands that to a job on the queue below; the browser
    | then polls until the media is ready.
    |
    */

    'processing' => env('MEDIA_PROCESSING', 'sync'),

    'queue' => env('MEDIA_QUEUE', 'media'),

    // Memory allowed while an image is decoded for its thumbnail.
    'memory_limit' => env('MEDIA_MEMORY_LIMIT', '1024M'),

    /*
    |--------------------------------------------------------------------------
    | What may be uploaded
    |--------------------------------------------------------------------------
    |
    | The type is read from the file's own bytes, never from what the client
    | says. Anything not listed is refused: SVG, HTML, scripts, executables,
    | archives. The docs leave the per-file size to the plan and the plans
    | carry no such key yet, so these caps are product defaults.
    |
    | mime => the extension used in the storage key.
    |
    */

    'kinds' => [
        'image' => [
            'max_bytes' => (int) env('MEDIA_MAX_IMAGE_BYTES', 20 * $mb),
            'mimes' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'],
        ],
        'gif' => [
            'max_bytes' => (int) env('MEDIA_MAX_GIF_BYTES', 20 * $mb),
            'mimes' => ['image/gif' => 'gif'],
        ],
        'video' => [
            'max_bytes' => (int) env('MEDIA_MAX_VIDEO_BYTES', 1024 * $mb),
            'mimes' => ['video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm'],
        ],
        'document' => [
            'max_bytes' => (int) env('MEDIA_MAX_DOCUMENT_BYTES', 100 * $mb),
            'mimes' => ['application/pdf' => 'pdf'],
        ],
    ],

    // Width x height above which an image is refused (decompression bombs).
    'max_image_pixels' => (int) env('MEDIA_MAX_IMAGE_PIXELS', 64_000_000),

    'thumbnail' => [
        // Longest edge, in pixels.
        'size' => 480,
        'quality' => 78,
    ],

    /*
    |--------------------------------------------------------------------------
    | Video
    |--------------------------------------------------------------------------
    |
    | Videos are read with ffprobe (size, duration, codecs, frame rate, audio)
    | and get a poster frame from ffmpeg. Both binaries ship in the Docker
    | images. Where they are missing, or with MEDIA_FFMPEG=false, videos are
    | stored without those facts and without a poster.
    |
    */

    'ffmpeg' => [
        'enabled' => (bool) env('MEDIA_FFMPEG', true),
        // A name looked up on PATH, or an absolute path.
        'ffprobe' => env('MEDIA_FFPROBE_BINARY', 'ffprobe'),
        'ffmpeg' => env('MEDIA_FFMPEG_BINARY', 'ffmpeg'),
        // Hard limits, in seconds: the process is killed when it runs longer.
        'probe_timeout' => (int) env('MEDIA_FFPROBE_TIMEOUT', 30),
        'poster_timeout' => (int) env('MEDIA_FFMPEG_TIMEOUT', 60),
        // Longest edge of the frame ffmpeg hands over for the thumbnail.
        'poster_max_edge' => 1280,
    ],

    /*
    |--------------------------------------------------------------------------
    | Serving and retention
    |--------------------------------------------------------------------------
    */

    // Minutes a signed address handed to the browser stays valid.
    'url_ttl' => 30,

    // Days a deleted file is kept in storage before it is removed for good.
    'purge_after' => 7,

    /*
    |--------------------------------------------------------------------------
    | Import from a link
    |--------------------------------------------------------------------------
    |
    | Files named by an https link (batch rows) are fetched by this app and
    | then treated like an upload. The per-kind caps above still apply; this
    | is the most that is ever downloaded, and how long one fetch may take.
    |
    */

    'url_import' => [
        'max_bytes' => (int) env('MEDIA_URL_IMPORT_MAX_BYTES', 100 * $mb),
        'timeout' => (int) env('MEDIA_URL_IMPORT_TIMEOUT', 20),
    ],

];
