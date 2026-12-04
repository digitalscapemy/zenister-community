<?php

namespace App\Http\Controllers\Media;

use App\Actions\Media\CompleteUpload;
use App\Actions\Media\DeleteMedia;
use App\Actions\Media\StartUpload;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Media\MediaPresenter;
use App\Media\MediaStorage;
use App\Models\Media;
use App\Models\Team;
use Aws\Exception\AwsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The workspace media library, as JSON for the media picker and the
 * composer. Every lookup happens inside the workspace in the URL.
 */
class MediaController extends Controller
{
    /**
     * The library, newest first. `search` matches the file name and the alt
     * text, `kind` narrows to one or more kinds, `cursor` continues a list.
     */
    public function index(Request $request, Entitlements $entitlements): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewPosts);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'kind' => ['nullable', 'array'],
            'kind.*' => ['string', Rule::enum(MediaKind::class)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string', 'max:500'],
        ]);

        $team = $this->team($request);
        $search = trim((string) ($filters['search'] ?? ''));

        $page = Media::query()
            ->forTeam($team)
            ->whereIn('status', [MediaStatus::Ready->value, MediaStatus::Processing->value])
            ->when($filters['kind'] ?? [], fn ($query, array $kinds) => $query->whereIn('kind', $kinds))
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';

                $query->where(fn ($query) => $query
                    ->whereRaw("lower(original_name) like ? escape '\\'", [$like])
                    ->orWhereRaw("lower(coalesce(alt_text, '')) like ? escape '\\'", [$like]));
            })
            ->with(['thumbnail', 'uploader:id,name', 'team'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate((int) ($filters['limit'] ?? 30));

        $plan = $entitlements->for($team);

        return response()->json([
            'data' => collect($page->items())->map(fn (Media $media) => MediaPresenter::present($media, $request->user()))->all(),
            'next_cursor' => $page->nextCursor()?->encode(),
            'usage' => [
                'used' => $plan->used(Limit::MediaStorage),
                'allowed' => $plan->limit(Limit::MediaStorage),
            ],
            'limits' => $this->limits(),
        ]);
    }

    /**
     * Open an upload session. The answer holds one address per part; the
     * browser PUTs the file's bytes there, then calls `complete`.
     */
    public function store(Request $request, StartUpload $action, MediaStorage $storage): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::UploadMedia);

        $input = $request->validate([
            'filename' => ['required', 'string', 'max:255'],
            'content_type' => ['required', 'string', 'max:100'],
            'size_bytes' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $media = $action->handle(
                $this->team($request),
                $request->user(),
                $input['filename'],
                $input['content_type'],
                (int) $input['size_bytes'],
            );
        } catch (AwsException $e) {
            // R2 refused to open the upload (wrong key, bucket or permission):
            // say what it said instead of a bare 500.
            report($e);

            // Only a platform admin sees what R2 said; everyone else a plain sentence.
            $message = $request->user()->canAccessAdmin()
                ? 'Media storage refused the upload: '.($e->getAwsErrorCode() ?? 'unknown error').($e->getAwsErrorMessage() ? ' ('.Str::limit((string) $e->getAwsErrorMessage(), 200).')' : '').'. Check Cloudflare R2 in /admin.'
                : 'Media storage is not available right now. Try again later.';

            return response()->json(['message' => $message], 503);
        }

        $expiresAt = $media->upload_expires_at ?? now()->addMinutes((int) config('media.upload_ttl'));

        return response()->json([
            ...MediaPresenter::present($media, $request->user()),
            'upload' => [
                'part_size_bytes' => $storage->partSize(),
                'expires_at' => $expiresAt->toIso8601String(),
                'parts' => $storage->partUrls($media, $expiresAt),
            ],
        ], 201);
    }

    /**
     * Close the upload session once every part is in storage.
     */
    public function complete(Request $request, CompleteUpload $action): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::UploadMedia);

        $media = $this->media($request);

        // An upload is finished by whoever started it.
        abort_unless($media->uploaded_by === $request->user()->id, 403);

        $input = $request->validate([
            'parts' => ['required', 'array', 'min:1', 'max:10000'],
            'parts.*.part_number' => ['required', 'integer', 'min:1', 'max:10000', 'distinct'],
            'parts.*.etag' => ['required', 'string', 'max:200'],
        ]);

        $parts = array_map(fn (array $part) => [
            'part_number' => (int) $part['part_number'],
            'etag' => (string) $part['etag'],
        ], array_values($input['parts']));

        return response()->json(MediaPresenter::present($action->handle($media, $parts), $request->user()));
    }

    /**
     * One media item; polled while it is `processing`.
     */
    public function show(Request $request): JsonResponse
    {
        Gate::authorize('workspace', TeamPermission::ViewPosts);

        return response()->json(MediaPresenter::present($this->media($request), $request->user()));
    }

    /**
     * Change the alt text.
     */
    public function update(Request $request): JsonResponse
    {
        $media = $this->media($request);

        abort_unless(MediaPresenter::canManage($request->user(), $media), 403);

        $input = $request->validate([
            'alt_text' => ['present', 'nullable', 'string', 'max:1000'],
        ]);

        $altText = trim((string) $input['alt_text']);

        $media->forceFill(['alt_text' => $altText === '' ? null : $altText])->save();

        return response()->json(MediaPresenter::present($media, $request->user()));
    }

    /**
     * Delete from the library. Refused with `resource_in_use` while a
     * scheduled post still needs the file.
     */
    public function destroy(Request $request, DeleteMedia $action): JsonResponse
    {
        $media = $this->media($request);

        abort_unless(MediaPresenter::canManage($request->user(), $media), 403);

        $action->handle($media);

        return response()->json(null, 204);
    }

    /**
     * What may be uploaded, so the browser can refuse a file before sending it.
     *
     * @return array<string, array{max_bytes: int, content_types: list<string>}>
     */
    private function limits(): array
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

    private function team(Request $request): Team
    {
        // EnsureTeamMembership has made the workspace in the URL the current one.
        return $request->user()->currentTeam ?? abort(403);
    }

    /**
     * The media item in the URL, looked up inside the current workspace.
     * Never by route model binding, so no lookup can skip the workspace.
     */
    private function media(Request $request): Media
    {
        $id = $request->route('media');

        abort_unless(is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return Media::query()
            ->forTeam($this->team($request))
            ->with(['thumbnail', 'uploader:id,name', 'team'])
            ->findOrFail($id);
    }
}
