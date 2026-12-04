<?php

namespace App\Batch;

use App\Enums\BatchRowStatus;
use App\Models\BatchImport;
use App\Models\BatchRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Writes the rows of a batch. Every row that is written has been checked
 * (RowChecker), so its status and issues are never stale. No permission is
 * decided here: the actions in App\Actions\Batch do that.
 */
class BatchRows
{
    private const CHUNK = 200;

    public function __construct(private RowChecker $checker) {}

    /**
     * Add rows at the end of the batch.
     *
     * @param  list<array<string, mixed>>  $rows  Row data (see RowData), already merged.
     * @return int The number of the first row that was added.
     *
     * @throws ValidationException when the batch would hold too many rows
     */
    public function append(BatchImport $batch, array $rows): int
    {
        return DB::transaction(function () use ($batch, $rows) {
            // One writer at a time per batch, so row numbers are never handed out twice.
            BatchImport::query()->whereKey($batch->id)->lockForUpdate()->first();

            $existing = BatchRow::query()->where('batch_import_id', $batch->id)->count();

            if ($existing + count($rows) > BatchImport::MAX_ROWS) {
                throw ValidationException::withMessages([
                    'rows' => 'A batch can hold up to '.number_format(BatchImport::MAX_ROWS).' rows. This would make '.number_format($existing + count($rows)).'.',
                ]);
            }

            $first = (int) BatchRow::query()->where('batch_import_id', $batch->id)->max('row_no') + 1;
            $context = $this->checker->context($batch);
            $now = now();
            $number = $first;

            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                $records = [];

                foreach ($chunk as $data) {
                    $result = $this->checker->check($context, $data);

                    $records[] = [
                        'id' => (string) Str::orderedUuid(),
                        'team_id' => $batch->team_id,
                        'batch_import_id' => $batch->id,
                        'row_no' => $number++,
                        'status' => $result->status()->value,
                        'data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'issues' => $result->issues === [] ? null : json_encode($result->issues, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                BatchRow::query()->insert($records);
            }

            $batch->syncCounts();

            return $first;
        });
    }

    /**
     * Apply the same changes to some rows and check them again. Rows that
     * became posts, or are waiting in a scheduling run, are left alone.
     *
     * @param  list<string>|null  $ids  Null = every row of the batch.
     * @param  array<string, mixed>  $changes  See RowData::merge.
     * @return int How many rows were written.
     */
    public function update(BatchImport $batch, ?array $ids, array $changes): int
    {
        return DB::transaction(function () use ($batch, $ids, $changes) {
            $written = $this->each($batch, $ids, function (BatchRow $row, RowContext $context) use ($changes) {
                $data = RowData::merge($row->data, $changes);

                return $this->store($row, $data, $this->checker->check($context, $data));
            });

            $batch->syncCounts();

            return $written;
        });
    }

    /**
     * Check rows again without changing them: after the batch's timezone or
     * default channels changed, or right before scheduling.
     *
     * @param  (callable(BatchRow, RowResult): void)|null  $seen  Called for every row that was checked.
     */
    public function recheck(BatchImport $batch, ?callable $seen = null): void
    {
        DB::transaction(function () use ($batch, $seen) {
            $this->each($batch, null, function (BatchRow $row, RowContext $context) use ($seen) {
                $result = $this->checker->check($context, $row->data);
                $changed = $this->store($row, $row->data, $result);

                if ($seen !== null) {
                    $seen($row, $result);
                }

                return $changed;
            });

            $batch->syncCounts();
        });
    }

    /**
     * Remove rows. Rows that became posts stay, as the record of what the
     * batch did.
     *
     * @param  list<string>  $ids
     */
    public function delete(BatchImport $batch, array $ids): int
    {
        $deleted = 0;

        foreach (array_chunk($ids, 500) as $chunk) {
            $deleted += BatchRow::query()
                ->where('batch_import_id', $batch->id)
                ->whereIn('id', $chunk)
                ->whereIn('status', self::open())
                ->delete();
        }

        $batch->syncCounts();

        return $deleted;
    }

    /**
     * Write a row's data and what the check said, when anything differs.
     *
     * @param  array<string, mixed>  $data
     */
    public function store(BatchRow $row, array $data, RowResult $result): bool
    {
        $issues = $result->issues === [] ? null : $result->issues;

        if ($row->status === $result->status() && $row->issues == $issues && $row->data == $data) {
            return false;
        }

        $row->forceFill(['data' => $data, 'status' => $result->status(), 'issues' => $issues])->save();

        return true;
    }

    /**
     * @param  list<string>|null  $ids
     * @param  callable(BatchRow, RowContext): bool  $do  Returns whether it wrote the row.
     */
    private function each(BatchImport $batch, ?array $ids, callable $do): int
    {
        $context = $this->checker->context($batch);
        $written = 0;

        // Locked: two changes to one row (two cells left in quick succession) are applied one after the other.
        $query = BatchRow::query()
            ->where('batch_import_id', $batch->id)
            ->whereIn('status', self::open())
            ->lockForUpdate();

        $run = function ($rows) use ($do, $context, &$written): void {
            foreach ($rows as $row) {
                $written += $do($row, $context) ? 1 : 0;
            }
        };

        if ($ids === null) {
            $query->chunkById(500, $run);

            return $written;
        }

        foreach (array_chunk($ids, 500) as $chunk) {
            $run((clone $query)->whereIn('id', $chunk)->orderBy('row_no')->get());
        }

        return $written;
    }

    /**
     * @return list<string>
     */
    private static function open(): array
    {
        return [BatchRowStatus::Valid->value, BatchRowStatus::Invalid->value, BatchRowStatus::Failed->value];
    }
}
