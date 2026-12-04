<?php

namespace App\Jobs;

use App\Audit\Audit;
use App\Mail\DataExportReadyMail;
use App\Models\DataExport;
use App\Privacy\DataExportBuilder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Build the archive of a data export, put it on the private disk and tell
 * the person it is ready. The file can be downloaded for
 * `retention.exports.download_days` days; `retention:prune` removes it.
 */
class BuildDataExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // Below the queue's retry_after (90 s).
    public int $timeout = 80;

    public function __construct(public string $exportId) {}

    public function handle(DataExportBuilder $builder): void
    {
        $export = DataExport::query()->with('user')->find($this->exportId);

        if ($export === null || $export->status !== DataExport::PENDING) {
            return;
        }

        $temporary = (string) tempnam(sys_get_temp_dir(), 'zen-export-zip-');

        try {
            $builder->build($export->user, $temporary);

            $path = 'exports/'.$export->user_id.'/'.$export->id.'.zip';
            $stream = fopen($temporary, 'r');

            if ($stream === false || ! Storage::disk($export->disk)->put($path, $stream)) {
                throw new RuntimeException('The export archive could not be stored.');
            }

            $export->forceFill([
                'status' => DataExport::READY,
                'path' => $path,
                'size_bytes' => filesize($temporary) ?: null,
                'ready_at' => now(),
                'expires_at' => now()->addDays((int) config('retention.exports.download_days', 7)),
                'error' => null,
            ])->save();

            Audit::system('account.data_export.ready', $export, ['size_bytes' => $export->size_bytes]);
        } catch (Throwable $e) {
            $this->markFailed($export, $e);

            throw $e;
        } finally {
            @unlink($temporary);
        }

        try {
            Mail::to($export->user)->send(new DataExportReadyMail($export));
        } catch (Throwable $e) {
            // The archive is there and shown in Settings; only the email failed.
            report($e);
        }
    }

    public function failed(?Throwable $e): void
    {
        $export = DataExport::query()->find($this->exportId);

        if ($export !== null && $export->status === DataExport::PENDING) {
            $this->markFailed($export, $e);
        }
    }

    private function markFailed(DataExport $export, ?Throwable $e): void
    {
        // The class only: an exception message can quote data.
        $export->forceFill(['status' => DataExport::FAILED, 'error' => $e === null ? 'unknown' : class_basename($e)])->save();
    }
}
