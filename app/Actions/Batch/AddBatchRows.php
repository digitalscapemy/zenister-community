<?php

namespace App\Actions\Batch;

use App\Batch\BatchAccess;
use App\Batch\BatchCsv;
use App\Batch\BatchRows;
use App\Batch\ChannelMatcher;
use App\Batch\RowData;
use App\Models\BatchImport;
use App\Models\BatchRow;
use App\Models\Channel;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Add rows to a batch: from CSV text (a file or a paste), as row data, or
 * as a number of empty rows to type into.
 */
class AddBatchRows
{
    public function __construct(private BatchRows $rows) {}

    /**
     * @param  array{csv?: string|null, rows?: list<array<string, mixed>>|null, blank?: int|null}  $input
     * @return array{added: int, from_row_no: int, columns: array<string, string>, ignored_columns: list<string>}
     *
     * @throws AuthorizationException|ValidationException
     */
    public function handle(User $actor, BatchImport $batch, array $input): array
    {
        $access = BatchAccess::for($actor, $batch->team);
        $access->authorize($access->canEdit($batch));

        $room = BatchImport::MAX_ROWS - BatchRow::query()->where('batch_import_id', $batch->id)->count();
        $parsed = is_string($input['csv'] ?? null) ? BatchCsv::parse($input['csv'], max(0, $room)) : null;

        $rows = $input['rows'] ?? null;

        if ($parsed === null && $rows === null) {
            $rows = array_fill(0, max(1, min(100, (int) ($input['blank'] ?? 1))), []);
        }

        return $this->into($batch, $parsed, $rows);
    }

    /**
     * Write the rows. The caller has decided that the member may.
     *
     * @param  array{columns: array<string, string>, ignored: list<string>, rows: list<array<string, string>>}|null  $parsed  From BatchCsv::parse.
     * @param  list<array<string, mixed>>|null  $rows  Row data, used when there is no CSV.
     * @return array{added: int, from_row_no: int, columns: array<string, string>, ignored_columns: list<string>}
     *
     * @throws ValidationException
     */
    public function into(BatchImport $batch, ?array $parsed, ?array $rows): array
    {
        $data = [];

        if ($parsed !== null) {
            $matcher = new ChannelMatcher(Channel::query()->where('team_id', $batch->team_id)->connected()->get());

            foreach ($parsed['rows'] as $cells) {
                $data[] = RowData::fromCells($cells, $matcher);
            }
        } else {
            foreach ($rows ?? [] as $row) {
                $data[] = RowData::merge(RowData::blank(), $row);
            }
        }

        $first = $data === []
            ? (int) BatchRow::query()->where('batch_import_id', $batch->id)->max('row_no') + 1
            : $this->rows->append($batch, $data);

        return [
            'added' => count($data),
            'from_row_no' => $first,
            'columns' => $parsed['columns'] ?? [],
            'ignored_columns' => $parsed['ignored'] ?? [],
        ];
    }
}
