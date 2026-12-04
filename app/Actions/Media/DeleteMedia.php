<?php

namespace App\Actions\Media;

use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Enums\MediaStatus;
use App\Exceptions\MediaProblem;
use App\Media\MediaStorage;
use App\Models\Media;

/**
 * Remove a file from the library. Its space is free at once; the bytes are
 * removed from storage `media.purge_after` days later by `media:prune`
 * (docs/DATA-MODEL.md, retention). A file a scheduled post still needs is
 * refused.
 *
 * An upload that was never completed (cancelled in the browser) holds
 * nothing worth keeping: its parts and its row are removed right away.
 */
class DeleteMedia
{
    public function __construct(
        private Entitlements $entitlements,
        private MediaStorage $storage,
    ) {}

    /**
     * @throws MediaProblem when the file is still in use
     */
    public function handle(Media $media): void
    {
        if ($media->deleted_at !== null) {
            return;
        }

        if ($media->status === MediaStatus::AwaitingUpload) {
            $this->storage->abortUpload($media);
            $media->delete();
            $this->entitlements->forget($media->team_id);

            return;
        }

        if ($media->isInUse()) {
            throw MediaProblem::inUse();
        }

        $media->forceFill(['deleted_at' => now()])->save();

        $this->entitlements->forget($media->team_id);

        Audit::record('media.deleted', $media, [
            'name' => $media->original_name,
            'kind' => $media->kind,
            'size_bytes' => $media->size_bytes,
        ], team: $media->team, summary: $media->original_name);
    }
}
