<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Media\CompleteUpload;
use App\Actions\Media\StartUpload;
use App\Api\ApiTime;
use App\Api\Input;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Api\Resources\MediaResource;
use App\Media\MediaStorage;
use App\Models\Media;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Media for posts (docs/API.md section 4.4): open an upload session, PUT
 * the parts straight to storage, complete, then wait for `ready`. The same
 * actions as the app's media library.
 *
 * Importing from a URL (`source_url`) and upload links (E15, E16) are not
 * part of the API yet.
 */
class MediaController extends ApiController
{
    /**
     * E12 · `POST /media`: open an upload session.
     */
    public function store(Request $request, StartUpload $action, MediaStorage $storage): JsonResponse
    {
        $body = Input::body($request, ['filename' => true, 'content_type' => true, 'size_bytes' => true, 'source_url' => true]);

        if (array_key_exists('source_url', $body)) {
            throw Problem::invalid('source_url', 'invalid_value', 'Importing from a URL is not available through the API yet. Upload the file instead.');
        }

        $input = Validator::make($body, [
            'filename' => ['required', 'string', 'max:255'],
            'content_type' => ['required', 'string', 'max:100'],
            'size_bytes' => ['required', 'integer', 'min:1'],
        ])->validate();

        $context = $this->context($request);

        $media = $action->handle($context->team, $context->actor, $input['filename'], $input['content_type'], (int) $input['size_bytes']);

        if (! $context->livemode()) {
            $media->forceFill(['livemode' => false])->save();
        }

        $expiresAt = $media->upload_expires_at ?? now()->addMinutes((int) config('media.upload_ttl'));

        return response()->json([
            ...MediaResource::present($media),
            'upload' => [
                'part_size_bytes' => $storage->partSize(),
                'expires_at' => ApiTime::format($expiresAt),
                'parts' => $storage->partUrls($media, $expiresAt),
            ],
        ], 201);
    }

    /**
     * E13 · `POST /media/{media_id}/complete`: close the session once
     * every part is in storage.
     */
    public function complete(Request $request, CompleteUpload $action): JsonResponse
    {
        $body = Input::body($request, ['parts' => ['*' => ['part_number' => true, 'etag' => true]]]);

        $input = Validator::make($body, [
            'parts' => ['required', 'array', 'min:1', 'max:10000'],
            'parts.*.part_number' => ['required', 'integer', 'min:1', 'max:10000', 'distinct'],
            'parts.*.etag' => ['required', 'string', 'max:200'],
        ])->validate();

        $parts = array_map(fn (array $part) => [
            'part_number' => (int) $part['part_number'],
            'etag' => (string) $part['etag'],
        ], array_values($input['parts']));

        return response()->json(MediaResource::present($action->handle($this->media($request), $parts)));
    }

    /**
     * E14 · `GET /media/{media_id}`. Poll here while it is `processing`.
     */
    public function show(Request $request): JsonResponse
    {
        Input::query($request, []);

        return response()->json(MediaResource::present($this->media($request)));
    }

    /**
     * The media item in the path, looked up inside the key's workspace.
     */
    private function media(Request $request): Media
    {
        $id = $this->id($request, 'media', PublicId::MEDIA, 'media');

        return Media::query()
            ->forTeam($this->context($request)->team)
            ->with(['thumbnail', 'uploader:id,name', 'team'])
            ->find($id) ?? throw Problem::notFound('media', $request->route('media'));
    }
}
