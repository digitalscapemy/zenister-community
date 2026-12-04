<?php

namespace App\Http\Controllers\Api\Hosted;

use App\Api\PublicId;
use App\Api\UploadLinks\UploadLink;
use App\Api\UploadLinks\UploadLinkClosed;
use App\Api\UploadLinks\UploadLinks;
use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Http\Controllers\Controller;
use App\Media\MediaFailure;
use App\Media\MediaStorage;
use App\Models\Media;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page behind a media upload link, and the JSON it talks to
 * (App\Api\UploadLinks\UploadLinks). Nobody is signed in here: the link's
 * token is the permission, and all it permits is adding files to one
 * workspace's library within the link's limits.
 *
 *   GET    /u/{link}?t=…                     the page
 *   POST   /u/{link}/files                   open an upload session
 *   POST   /u/{link}/files/{media}/complete  close it
 *   GET    /u/{link}/files/{media}           poll while it is checked
 *   DELETE /u/{link}/files/{media}           take a file back
 *   POST   /u/{link}/done                    "Done": the link is used up
 *
 * The page sends the token back in the `X-Upload-Token` header. The bytes
 * go straight to storage, to the signed part addresses, as in the app.
 */
class UploadLinkController extends Controller
{
    /** Header the page sends the token in. */
    public const TOKEN_HEADER = 'X-Upload-Token';

    public function __construct(private UploadLinks $links) {}

    public function show(Request $request): Response
    {
        try {
            $link = $this->links->open($request->route('link'), $request->query('t'));
        } catch (UploadLinkClosed) {
            abort(404);
        }

        $reason = $this->links->refusal($link);

        if ($reason === null) {
            $this->links->markOpened($link);
        }

        $response = Inertia::render('media/upload-link', [
            'link' => [
                'id' => PublicId::encode(PublicId::UPLOAD_LINK, $link->id),
                'workspace' => $link->team->name,
                // open, expired, completed or revoked.
                'state' => $reason ?? 'open',
                'maxFiles' => $link->max_files,
                'maxTotalBytes' => $link->max_total_bytes,
                'expiresAt' => $link->expires_at->toIso8601String(),
            ],
            'files' => array_values($this->links->counted($link)
                ->filter(fn (Media $media) => $media->status !== MediaStatus::AwaitingUpload)
                ->map(fn (Media $media) => self::present($media))
                ->all()),
            'limits' => self::limits(),
            'tokenHeader' => self::TOKEN_HEADER,
        ])->toResponse($request);

        // The address holds the token: keep it out of other sites' logs and out of search engines.
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function store(Request $request, MediaStorage $storage): JsonResponse
    {
        $link = $this->link($request);

        $input = $request->validate([
            'filename' => ['required', 'string', 'max:255'],
            'content_type' => ['required', 'string', 'max:100'],
            'size_bytes' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $media = $this->links->start($link, $input['filename'], $input['content_type'], (int) $input['size_bytes']);
        } catch (UploadLinkClosed $closed) {
            return self::closed($closed);
        }

        $expiresAt = $media->upload_expires_at ?? now()->addMinutes((int) config('media.upload_ttl'));

        return response()->json([
            ...self::present($media),
            'upload' => [
                'part_size_bytes' => $storage->partSize(),
                'expires_at' => $expiresAt->toIso8601String(),
                'parts' => $storage->partUrls($media, $expiresAt),
            ],
        ], 201);
    }

    public function complete(Request $request): JsonResponse
    {
        $link = $this->link($request);
        $media = $this->media($request, $link);

        $input = $request->validate([
            'parts' => ['required', 'array', 'min:1', 'max:10000'],
            'parts.*.part_number' => ['required', 'integer', 'min:1', 'max:10000', 'distinct'],
            'parts.*.etag' => ['required', 'string', 'max:200'],
        ]);

        $parts = array_map(fn (array $part) => [
            'part_number' => (int) $part['part_number'],
            'etag' => (string) $part['etag'],
        ], array_values($input['parts']));

        try {
            $media = $this->links->complete($link, $media, $parts);
        } catch (UploadLinkClosed $closed) {
            return self::closed($closed);
        }

        return response()->json([...self::present($media), 'link_state' => $link->refresh()->completed_at === null ? 'open' : 'completed']);
    }

    public function showFile(Request $request): JsonResponse
    {
        $link = $this->link($request);

        return response()->json(self::present($this->media($request, $link)));
    }

    public function destroy(Request $request): JsonResponse
    {
        $link = $this->link($request);
        $media = $this->media($request, $link);

        try {
            $this->links->discard($link, $media);
        } catch (UploadLinkClosed $closed) {
            return self::closed($closed);
        }

        return response()->json(null, 204);
    }

    public function done(Request $request): JsonResponse
    {
        $link = $this->links->finish($this->link($request));

        return response()->json(['state' => $link->status()]);
    }

    /**
     * A file as the page shows it. Never the address of the file itself:
     * the link adds files, it does not hand them out.
     *
     * @return array<string, mixed>
     */
    private static function present(Media $media): array
    {
        return [
            'id' => PublicId::encode(PublicId::MEDIA, $media->id),
            'status' => $media->status->value,
            'kind' => $media->kind,
            'filename' => $media->original_name,
            'size_bytes' => $media->size_bytes,
            'thumbnail_url' => $media->status === MediaStatus::Ready ? $media->thumbnailUrl() : null,
            'error' => $media->status === MediaStatus::Failed ? [
                'code' => (string) $media->error_code,
                'message' => MediaFailure::message((string) $media->error_code),
            ] : null,
        ];
    }

    /**
     * What may be uploaded, so the browser can refuse a file before sending it.
     *
     * @return array<string, array{max_bytes: int, content_types: list<string>}>
     */
    private static function limits(): array
    {
        $limits = [];

        foreach (MediaKind::cases() as $kind) {
            $limits[$kind->value] = [
                'max_bytes' => $kind->maxBytes(),
                'content_types' => array_keys($kind->mimes()),
            ];
        }

        return $limits;
    }

    /**
     * The link of a JSON request: the ID in the path and the token in the header.
     */
    private function link(Request $request): UploadLink
    {
        try {
            return $this->links->open($request->route('link'), $request->header(self::TOKEN_HEADER));
        } catch (UploadLinkClosed) {
            abort(404);
        }
    }

    private function media(Request $request, UploadLink $link): Media
    {
        return $this->links->file($link, $request->route('media')) ?? abort(404);
    }

    private static function closed(UploadLinkClosed $closed): JsonResponse
    {
        return response()->json([
            'code' => 'upload_link_'.$closed->reason,
            'detail' => $closed->getMessage(),
        ], Response::HTTP_GONE);
    }
}
