<?php

namespace App\Actions\Batch;

use App\Batch\BatchAccess;
use App\Batch\BatchRows;
use App\Models\BatchImport;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Remove rows from a batch. Rows that became posts stay.
 */
class DeleteBatchRows
{
    public function __construct(private BatchRows $rows) {}

    /**
     * @param  list<string>  $ids
     * @return int How many rows were removed.
     *
     * @throws AuthorizationException
     */
    public function handle(User $actor, BatchImport $batch, array $ids): int
    {
        $access = BatchAccess::for($actor, $batch->team);
        $access->authorize($access->canEdit($batch));

        return $this->rows->delete($batch, $ids);
    }
}
