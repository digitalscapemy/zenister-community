<?php

namespace App\Actions\Media;

use App\Enums\MediaStatus;
use App\Exceptions\MediaProblem;
use App\Jobs\Media\ProcessMediaJob;
use App\Media\MediaStorage;
use App\Models\Media;

/**
 * Close an upload session: put the parts together in storage, then check
 * the file (ProcessMedia), inline or on the queue.
 */
class CompleteUpload
{
    public function __construct(
        private MediaStorage $storage,
        private ProcessMedia $process,
    ) {}

    /**
     * @param  list<array{part_number: int, etag: string}>  $parts
     *
     * @throws MediaProblem when the session is closed or parts are missing
     */
    public function handle(Media $media, array $parts): Media
    {
        if ($media->status !== MediaStatus::AwaitingUpload) {
            throw MediaProblem::invalidState($media->status->value, 'This upload has already been completed.');
        }

        if ($media->upload_expires_at !== null && $media->upload_expires_at->isPast()) {
            throw MediaProblem::invalidState($media->status->value, 'This upload took too long and has expired. Start it again.');
        }

        // Only one request gets to complete an upload.
        $claimed = Media::query()
            ->whereKey($media->id)
            ->where('status', MediaStatus::AwaitingUpload->value)
            ->update(['status' => MediaStatus::Processing->value, 'updated_at' => now()]);

        if ($claimed === 0) {
            throw MediaProblem::invalidState(MediaStatus::Processing->value, 'This upload has already been completed.');
        }

        try {
            $this->storage->completeUpload($media, $parts);
        } catch (MediaProblem $e) {
            // The parts can still be sent again while the session is open.
            Media::query()->whereKey($media->id)->update(['status' => MediaStatus::AwaitingUpload->value]);

            throw $e;
        }

        $media->forceFill(['status' => MediaStatus::Processing, 'upload_id' => null, 'upload_expires_at' => null])->save();

        if (config('media.processing') === 'queue') {
            ProcessMediaJob::dispatch($media->id);

            return $media;
        }

        return $this->process->handle($media);
    }
}
