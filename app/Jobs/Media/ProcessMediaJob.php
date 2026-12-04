<?php

namespace App\Jobs\Media;

use App\Actions\Media\ProcessMedia;
use App\Models\Media;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Check an uploaded file and make its thumbnail, off the request. Used when
 * `media.processing` is "queue".
 */
class ProcessMediaJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public string $mediaId)
    {
        $this->onQueue((string) config('media.queue'));
    }

    public function handle(ProcessMedia $process): void
    {
        $media = Media::query()->find($this->mediaId);

        if ($media !== null) {
            $process->handle($media);
        }
    }
}
