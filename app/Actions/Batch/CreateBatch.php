<?php

namespace App\Actions\Batch;

use App\Audit\Audit;
use App\Batch\BatchAccess;
use App\Batch\BatchCsv;
use App\Models\BatchImport;
use App\Models\Channel;
use App\Models\Team;
use App\Models\User;
use App\Posts\ScheduleTime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Start a batch: empty, or filled from a CSV (a file, or cells pasted from
 * a spreadsheet).
 *
 * Input, all keys optional:
 *   name         string
 *   source       csv | paste | grid
 *   csv          string   the CSV text; its structure is checked before anything is written
 *   rows         list     row data (see App\Batch\RowData), instead of `csv`
 *   blank        int      that many empty rows to type into, instead of `csv` or `rows`
 *   timezone     IANA name the rows' days and times are read in; default: the workspace's
 *   channel_ids  list     where rows go that name no channel
 */
class CreateBatch
{
    public function __construct(private AddBatchRows $add) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{batch: BatchImport, import: array{added: int, from_row_no: int, columns: array<string, string>, ignored_columns: list<string>}}
     *
     * @throws AuthorizationException|ValidationException
     */
    public function handle(User $actor, Team $team, array $input): array
    {
        $access = BatchAccess::for($actor, $team);
        $access->authorize($access->canCreate());

        $channelIds = self::channelIds($team, $input['channel_ids'] ?? []);
        $parsed = is_string($input['csv'] ?? null) ? BatchCsv::parse($input['csv']) : null;

        return DB::transaction(function () use ($actor, $team, $input, $channelIds, $parsed) {
            $batch = BatchImport::query()->create([
                'team_id' => $team->id,
                'created_by' => $actor->id,
                'name' => self::name($input['name'] ?? null),
                'source' => in_array($input['source'] ?? null, ['csv', 'paste', 'grid'], true) ? $input['source'] : ($parsed === null ? 'grid' : 'csv'),
                'column_map' => $parsed['columns'] ?? null,
                'defaults' => ['channel_ids' => $channelIds],
                'timezone' => ScheduleTime::zone($team, $input['timezone'] ?? null),
            ]);

            $batch->setRelation('team', $team);

            $rows = $input['rows'] ?? null;

            if ($parsed === null && $rows === null && (int) ($input['blank'] ?? 0) > 0) {
                $rows = array_fill(0, min(100, (int) $input['blank']), []);
            }

            $import = $this->add->into($batch, $parsed, $rows);

            Audit::record('batch.created', $batch, [
                'source' => $batch->source,
                'rows' => $import['added'],
            ], $team, summary: $batch->name, actor: $actor);

            return ['batch' => $batch->refresh(), 'import' => $import];
        });
    }

    /**
     * Only channels of this workspace that are still connected can be defaults.
     *
     * @return list<string>
     *
     * @throws ValidationException
     */
    public static function channelIds(Team $team, mixed $ids): array
    {
        $ids = array_values(array_unique(array_filter(is_array($ids) ? $ids : [], 'is_string')));

        if ($ids === []) {
            return [];
        }

        $found = Channel::query()->where('team_id', $team->id)->connected()->whereIn('id', $ids)->pluck('id')->all();

        if (count($found) !== count($ids)) {
            throw ValidationException::withMessages(['channel_ids' => 'One of those channels is not connected to this workspace.']);
        }

        return $ids;
    }

    public static function name(mixed $name): ?string
    {
        $name = is_string($name) ? trim($name) : '';

        return $name === '' ? null : mb_substr($name, 0, 120);
    }
}
