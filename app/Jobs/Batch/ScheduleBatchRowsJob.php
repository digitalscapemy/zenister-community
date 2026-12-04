<?php

namespace App\Jobs\Batch;

use App\Actions\Batch\ProcessBatchRows;
use App\Enums\BatchStatus;
use App\Models\BatchImport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One chunk of a batch's scheduling run, then the next. All the rules live
 * in ProcessBatchRows.
 *
 * The queue is only a hint that work is waiting; the truth is the rows that
 * are still `queued`. A job that is lost leaves them queued, the screen
 * shows the run as stalled, and "Schedule" again starts a new job. So the
 * job is never retried by the queue itself.
 */
class ScheduleBatchRowsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Below the queue's retry_after (90), so a slow chunk is not handed out twice. */
    public int $timeout = 80;

    public function __construct(public string $batchId) {}

    public function handle(ProcessBatchRows $process): void
    {
        if ($process->handle($this->batchId)) {
            self::dispatch($this->batchId);
        }
    }

    /**
     * The chunk died of something that is ours to fix. The rows it did not
     * reach are still queued; the batch says it stopped and can be resumed.
     */
    public function failed(?Throwable $exception): void
    {
        BatchImport::query()
            ->whereKey($this->batchId)
            ->where('status', BatchStatus::Scheduling->value)
            ->update([
                'status' => BatchStatus::Failed->value,
                'error' => 'Scheduling stopped before every row was done. Press Schedule to carry on; nothing will be scheduled twice.',
                'updated_at' => now(),
            ]);
    }
}
