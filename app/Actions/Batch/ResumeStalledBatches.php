<?php

namespace App\Actions\Batch;

use App\Audit\Audit;
use App\Enums\BatchRowStatus;
use App\Enums\BatchStatus;
use App\Jobs\Batch\ScheduleBatchRowsJob;
use App\Models\BatchImport;
use App\Models\BatchRow;
use Illuminate\Support\Facades\Cache;

/**
 * Carry on, without anyone pressing a button, the scheduling runs that
 * stopped half way:
 *
 * - a run whose job was lost (the batch is still `scheduling` but has not
 *   moved for a while) gets a new job;
 * - a run whose job died (`failed`) while rows are still queued is started
 *   again, a few times a day at most, so a row that keeps breaking the
 *   run does not spin for ever. After that the "Carry on scheduling"
 *   button on the Batch screen is the way.
 *
 * Nothing is scheduled twice: the rows that are left are the ones still
 * `queued`, one worker holds a batch at a time (ProcessBatchRows), and a
 * row only ever becomes one post. Runs with `batches:resume`.
 */
class ResumeStalledBatches
{
    /** How often a day a run that died is started again by itself. */
    public const MAX_RESTARTS = 3;

    /**
     * @return int How many runs were carried on.
     */
    public function handle(): int
    {
        $resumed = 0;

        $batches = BatchImport::query()
            ->whereIn('status', [BatchStatus::Scheduling->value, BatchStatus::Failed->value])
            ->orderBy('progress_at')
            ->limit(200)
            ->get();

        foreach ($batches as $batch) {
            $resumed += match (true) {
                $batch->isStalled() => $this->nudge($batch),
                $batch->status === BatchStatus::Failed => $this->restart($batch),
                default => 0,
            };
        }

        return $resumed;
    }

    /**
     * A new job for a run that stopped moving. The time of its last
     * progress is moved on in the same breath, so the next pass does not
     * queue a second job before this one had its chance.
     */
    private function nudge(BatchImport $batch): int
    {
        $claimed = BatchImport::query()
            ->whereKey($batch->id)
            ->where('status', BatchStatus::Scheduling->value)
            // Only when it still has not moved: another pass, or the job itself, may have got there first.
            ->where(fn ($query) => $query
                ->whereNull('progress_at')
                ->orWhere('progress_at', '<', now()->subSeconds(BatchImport::STALLED_AFTER)))
            ->update(['progress_at' => now(), 'updated_at' => now()]);

        if ($claimed !== 1) {
            return 0;
        }

        ScheduleBatchRowsJob::dispatch($batch->id);

        return 1;
    }

    /**
     * Start a run that died again, when it still has rows to do and has
     * not been started again too often today.
     */
    private function restart(BatchImport $batch): int
    {
        $left = BatchRow::query()
            ->where('batch_import_id', $batch->id)
            ->where('status', BatchRowStatus::Queued->value)
            ->exists();

        if (! $left) {
            return 0;
        }

        $key = "batch-restarts:{$batch->id}";
        Cache::add($key, 0, now()->addDay());

        if ((int) Cache::increment($key) > self::MAX_RESTARTS) {
            return 0;
        }

        $claimed = BatchImport::query()
            ->whereKey($batch->id)
            ->where('status', BatchStatus::Failed->value)
            ->update([
                'status' => BatchStatus::Scheduling->value,
                'error' => null,
                'progress_at' => now(),
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return 0;
        }

        Audit::system('batch.resumed', $batch, ['after' => 'failed'], $batch->team, $batch->name);

        ScheduleBatchRowsJob::dispatch($batch->id);

        return 1;
    }
}
