<?php

namespace App\Actions\Batch;

use App\Audit\Audit;
use App\Batch\BatchAccess;
use App\Models\BatchImport;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Delete a batch and its rows. The posts it already made are ordinary posts
 * and stay where they are.
 */
class DeleteBatch
{
    /**
     * @throws AuthorizationException
     */
    public function handle(User $actor, BatchImport $batch): void
    {
        $access = BatchAccess::for($actor, $batch->team);
        $access->authorize($access->canEdit($batch));

        Audit::record('batch.deleted', $batch, [
            'rows' => $batch->total_rows,
            'scheduled' => $batch->scheduled_rows,
        ], $batch->team, summary: $batch->name, actor: $actor);

        $batch->delete();
    }
}
