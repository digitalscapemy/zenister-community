<?php

namespace App\Actions\Batch;

use App\Batch\BatchAccess;
use App\Batch\BatchRows;
use App\Models\BatchImport;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Change one row, or the same fields of many rows at once ("set these
 * channels on the selected rows"), and check them again. Rows that already
 * became posts are not touched: those are edited as posts.
 */
class UpdateBatchRows
{
    public function __construct(private BatchRows $rows) {}

    /**
     * @param  list<string>|null  $ids  Null = every row.
     * @param  array<string, mixed>  $changes  Any of text, date, time, channel_ids, media, post_type, title, link.
     * @return int How many rows changed.
     *
     * @throws AuthorizationException
     */
    public function handle(User $actor, BatchImport $batch, ?array $ids, array $changes): int
    {
        $access = BatchAccess::for($actor, $batch->team);
        $access->authorize($access->canEdit($batch));

        return $this->rows->update($batch, $ids, $changes);
    }
}
