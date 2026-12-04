<?php

namespace App\Http\Controllers\Media;

use App\Enums\MediaStatus;
use App\Exceptions\MediaProblem;
use App\Http\Controllers\Controller;
use App\Media\MediaStorage;
use App\Models\Media;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The local disk's stand-in for R2's presigned addresses: serve a file,
 * and take one part of an upload. Both routes are reachable only with a
 * signed, expiring address made by MediaStorage; the signature is the
 * permission, exactly as with a presigned R2 address. Unused once the
 * media disk points at R2.
 */
class MediaFileController extends Controller
{
    /** Content types files are served with, by the extension of the storage key. */
    private const TYPES = [
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'mp4' => 'video/mp4',
        'mov' => 'video/quicktime',
        'webm' => 'video/webm',
        'pdf' => 'application/pdf',
    ];

    /**
     * Serve a stored file.
     */
    public function show(Request $request, MediaStorage $storage, string $path): BinaryFileResponse
    {
        abort_if($storage->isRemote(), 404);
        abort_if(str_contains($path, '..') || str_starts_with($path, MediaStorage::PARTS), 404);

        $disk = $storage->disk();

        abort_unless($disk->exists($path), 404);

        return response()->file($disk->path($path), [
            // Never guessed from the bytes, and never anything a browser runs.
            'Content-Type' => self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=600',
        ]);
    }

    /**
     * Take one part of an upload. Answers with the part's ETag, which the
     * browser sends back when it completes the upload.
     */
    public function storePart(Request $request, MediaStorage $storage, string $media, int $part): Response
    {
        abort_if($storage->isRemote(), 404);

        $media = Media::query()->whereNull('deleted_at')->find($media) ?? abort(404);

        if ($media->status !== MediaStatus::AwaitingUpload) {
            throw MediaProblem::invalidState($media->status->value, 'This upload has already been completed.');
        }

        abort_if($part < 1 || $part > $storage->partCount($media->size_bytes), 404);

        $etag = $storage->storePart($media, $part, $request->getContent(true));

        return response('', 200, ['ETag' => '"'.$etag.'"']);
    }
}
