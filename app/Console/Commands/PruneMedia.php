<?php

namespace App\Console\Commands;

use App\Enums\MediaStatus;
use App\Media\MediaStorage;
use App\Models\Media;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Housekeeping for the media library (docs/DATA-MODEL.md, retention):
 * - files deleted by a member leave storage after `media.purge_after` days;
 * - uploads never completed are dropped after `media.abandon_after` hours;
 * - rows of failed uploads go the same way (their files are already gone).
 */
#[Signature('media:prune {--deleted-now : Remove deleted files from storage without waiting}')]
#[Description('Remove deleted media from storage and drop abandoned uploads')]
class PruneMedia extends Command
{
    public function handle(MediaStorage $storage): int
    {
        $purgeBefore = $this->option('deleted-now') ? now() : now()->subDays((int) config('media.purge_after'));
        $abandonedBefore = now()->subHours((int) config('media.abandon_after'));

        $purged = 0;
        $dropped = 0;

        Media::query()
            ->whereNotNull('deleted_at')
            ->where('deleted_at', '<=', $purgeBefore)
            ->with('variants')
            ->chunkById(100, function ($items) use ($storage, &$purged) {
                foreach ($items as $media) {
                    if ($media->isInUse()) {
                        continue;
                    }

                    $purged += $this->remove($storage, $media) ? 1 : 0;
                }
            });

        Media::query()
            ->whereIn('status', [MediaStatus::AwaitingUpload->value, MediaStatus::Failed->value])
            ->where('created_at', '<=', $abandonedBefore)
            ->with('variants')
            ->chunkById(100, function ($items) use ($storage, &$dropped) {
                foreach ($items as $media) {
                    if ($media->status === MediaStatus::AwaitingUpload) {
                        $storage->abortUpload($media);
                    }

                    $dropped += $this->remove($storage, $media) ? 1 : 0;
                }
            });

        $this->components->info("Removed {$purged} deleted files and {$dropped} unfinished uploads.");

        return self::SUCCESS;
    }

    private function remove(MediaStorage $storage, Media $media): bool
    {
        try {
            $storage->delete([$media->storage_key, ...$media->variantKeys()]);
            $media->delete();

            return true;
        } catch (QueryException) {
            // Still referenced by a post's history: the row stays, the bytes are gone.
            return false;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
