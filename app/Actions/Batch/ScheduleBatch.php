<?php

namespace App\Actions\Batch;

use App\Audit\Audit;
use App\Batch\BatchAccess;
use App\Batch\BatchQuota;
use App\Batch\BatchRows;
use App\Batch\RowResult;
use App\Enums\BatchRowStatus;
use App\Enums\BatchStatus;
use App\Exceptions\Batch\BatchOverPlanLimit;
use App\Exceptions\Posts\InvalidPostState;
use App\Jobs\Batch\ScheduleBatchRowsJob;
use App\Models\BatchImport;
use App\Models\BatchRow;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Schedule every row of a batch that is ready. Rows with something wrong
 * stay in the batch, untouched, to be fixed and scheduled later.
 *
 * In order: permission (the same as scheduling one post), every open row is
 * checked once more, the monthly allowance is held against the whole batch
 * (refused before anything is created when it does not fit), then the ready
 * rows are marked `queued` and a job turns them into posts in chunks
 * (ProcessBatchRows). The request itself creates no post, so it is quick
 * for 10 rows and for 5,000.
 *
 * Safe to call again: while a run is going, or after one stopped half way,
 * it only makes sure a job is working on the rows that are still queued.
 */
class ScheduleBatch
{
    public function __construct(
        private BatchRows $rows,
        private BatchQuota $quota,
    ) {}

    /**
     * @throws AuthorizationException|InvalidPostState|BatchOverPlanLimit
     */
    public function handle(User $actor, BatchImport $batch): BatchImport
    {
        $access = BatchAccess::for($actor, $batch->team);
        $access->authorize($access->canSchedule($batch));

        // A run is going (or its job was lost): never start a second one, just keep it moving.
        if ($batch->status === BatchStatus::Scheduling) {
            ScheduleBatchRowsJob::dispatch($batch->id);

            return $batch->refresh();
        }

        /** @var array<string, int> $needed */
        $needed = [];

        $this->rows->recheck($batch, function (BatchRow $row, RowResult $result) use (&$needed) {
            if ($result->valid()) {
                foreach ($result->targetsByMonth as $month => $count) {
                    $needed[$month] = ($needed[$month] ?? 0) + $count;
                }
            }
        });

        // Rows a stopped run left behind are taken along; they hold no reservation yet.
        $left = BatchRow::query()->where('batch_import_id', $batch->id)->where('status', BatchRowStatus::Queued->value)->count();

        if ($needed === [] && $left === 0) {
            throw new InvalidPostState($batch->total_rows === 0
                ? 'This batch has no rows yet.'
                : 'No row is ready to schedule. Fix the rows that are marked first.');
        }

        ksort($needed);
        $this->quota->ensure($batch->team, $needed);

        DB::transaction(function () use ($actor, $batch): void {
            $locked = BatchImport::query()->where('team_id', $batch->team_id)->lockForUpdate()->findOrFail($batch->id);

            // Someone else pressed "Schedule" in the same moment.
            if ($locked->status === BatchStatus::Scheduling) {
                return;
            }

            BatchRow::query()
                ->where('batch_import_id', $batch->id)
                ->where('status', BatchRowStatus::Valid->value)
                ->update(['status' => BatchRowStatus::Queued->value, 'updated_at' => now()]);

            $queued = BatchRow::query()->where('batch_import_id', $batch->id)->where('status', BatchRowStatus::Queued->value)->count();

            $locked->forceFill([
                'status' => BatchStatus::Scheduling,
                'scheduled_by' => $actor->id,
                'run_rows' => $queued,
                'error' => null,
                'started_at' => now(),
                'progress_at' => now(),
                'completed_at' => null,
            ])->save();

            $locked->syncCounts();

            Audit::record('batch.scheduled', $locked, [
                'rows' => $queued,
                'timezone' => $locked->timezone,
            ], $batch->team, summary: $locked->name, actor: $actor);
        });

        ScheduleBatchRowsJob::dispatch($batch->id);

        return $batch->refresh();
    }
}
