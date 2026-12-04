<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Batch\CreateBatch;
use App\Actions\Batch\DeleteBatch;
use App\Actions\Batch\ScheduleBatch;
use App\Api\ApiContext;
use App\Api\Input;
use App\Api\Pagination\CursorPaginator;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Api\Resources\BatchResource;
use App\Batch\BatchAccess;
use App\Batch\RowData;
use App\Enums\BatchRowStatus;
use App\Enums\BatchStatus;
use App\Enums\TeamPermission;
use App\Models\BatchImport;
use App\Models\BatchRow;
use App\Posts\ScheduleTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Batches (docs/API.md section 4.7): many posts written as rows and
 * scheduled in one go. The same two steps as the Batch screen:
 *
 *   1. `POST /batches` writes the rows and checks every one of them. No
 *      post exists yet: this is the dry run.
 *   2. `POST /batches/{batch_id}/schedule` turns the rows that are ready
 *      into scheduled posts, in the background.
 *
 * A batch makes real posts, so a test key reads batches and never writes
 * them.
 */
class BatchController extends ApiController
{
    private const ROW = [
        'text' => true,
        'scheduled_at' => true,
        'date' => true,
        'time' => true,
        'channel_ids' => true,
        'media_ids' => true,
        'media_urls' => true,
        'post_type' => true,
        'title' => true,
        'link' => true,
    ];

    public function __construct(private BatchResource $resource) {}

    /**
     * `GET /batches`. Sort: `-created_at` (fixed). A member who may not
     * manage other people's drafts sees their own batches.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            'status' => ['sometimes', 'string'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $access = $this->access($context);
        $statuses = Input::oneOf('status', $query['status'] ?? null, array_column(BatchStatus::cases(), 'value'));
        $own = ! $context->allows(TeamPermission::ManageAnyDraft);

        $batches = BatchImport::query()
            ->where('team_id', $context->team->id)
            ->when($own, fn ($batches) => $batches->where('created_by', $context->actor->id))
            ->when($statuses !== [], fn ($batches) => $batches->whereIn('status', $statuses))
            ->with('author');

        [$rows, $next] = CursorPaginator::paginate(
            $batches,
            'created_at',
            'id',
            true,
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            "batches|{$context->team->id}|".($own ? $context->actor->id : 'all').'|'.implode(',', $statuses),
            fn (BatchImport $batch) => $batch->getRawOriginal('created_at'),
            fn (BatchImport $batch) => $batch->id,
        );

        return $this->page(array_values($rows->map(fn (BatchImport $batch) => $this->resource->batch($batch->setRelation('team', $context->team), $access))->all()), $next);
    }

    /**
     * E28 · `POST /batches`: `rows` or `csv`, never both. Every row is
     * checked; rows with something wrong stay in the batch with their
     * issues and do not stop the others.
     */
    public function store(Request $request, CreateBatch $action): JsonResponse
    {
        $body = Input::body($request, [
            'name' => true,
            'timezone' => true,
            'channel_ids' => true,
            'rows' => ['*' => self::ROW],
            'csv' => true,
        ]);

        $input = Validator::make($body, [
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'channel_ids' => ['sometimes', 'array', 'max:50'],
            'channel_ids.*' => ['string', 'distinct'],
            'csv' => ['sometimes', 'string', 'max:'.BatchImport::MAX_CSV_BYTES],
            'rows' => ['sometimes', 'array', 'min:1', 'max:'.BatchImport::MAX_ROWS],
            'rows.*' => ['array'],
            'rows.*.text' => ['sometimes', 'nullable', 'string', 'max:'.RowData::MAX_TEXT],
            'rows.*.scheduled_at' => ['sometimes', 'nullable', 'string'],
            'rows.*.date' => ['sometimes', 'nullable', 'string', 'max:40'],
            'rows.*.time' => ['sometimes', 'nullable', 'string', 'max:40'],
            'rows.*.channel_ids' => ['sometimes', 'array', 'max:50'],
            'rows.*.channel_ids.*' => ['string'],
            'rows.*.media_ids' => ['sometimes', 'array', 'max:'.RowData::MAX_MEDIA],
            'rows.*.media_ids.*' => ['string'],
            'rows.*.media_urls' => ['sometimes', 'array', 'max:'.RowData::MAX_MEDIA],
            'rows.*.media_urls.*' => ['string', 'max:2000'],
            'rows.*.post_type' => ['sometimes', 'nullable', 'string', 'max:50'],
            'rows.*.title' => ['sometimes', 'nullable', 'string', 'max:500'],
            'rows.*.link' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ])->validate();

        if (isset($input['rows']) === isset($input['csv'])) {
            throw Problem::invalid('rows', isset($input['rows']) ? 'mutually_exclusive' : 'required', 'Send either `rows` or `csv`.');
        }

        $context = $this->context($request);
        $context->requireLive('write a batch: a batch makes real posts');

        $timezone = ScheduleTime::zone($context->team, $input['timezone'] ?? null);

        $rows = null;

        foreach (array_values($input['rows'] ?? []) as $index => $row) {
            $rows[] = self::row($row, $index, $timezone);
        }

        $result = $action->handle($context->actor, $context->team, [
            'name' => $input['name'] ?? null,
            'source' => isset($input['csv']) ? 'csv' : 'grid',
            'csv' => $input['csv'] ?? null,
            'rows' => $rows,
            'timezone' => $timezone,
            'channel_ids' => self::ids(PublicId::CHANNEL, $input['channel_ids'] ?? [], 'channel_ids', 'Channel does not exist in this workspace.'),
        ]);

        return response()->json([
            ...$this->resource->batch($result['batch']->setRelation('team', $context->team), $this->access($context)),
            'import' => [
                'added' => $result['import']['added'],
                'columns' => (object) $result['import']['columns'],
                'ignored_columns' => $result['import']['ignored_columns'],
            ],
        ], Response::HTTP_CREATED);
    }

    /**
     * E29 · `GET /batches/{batch_id}`.
     */
    public function show(Request $request): JsonResponse
    {
        Input::query($request, []);

        $context = $this->context($request);

        return response()->json($this->resource->batch($this->find($request, $context), $this->access($context)));
    }

    /**
     * E30 · `GET /batches/{batch_id}/rows`: every row with what is wrong
     * with it, and the post it became. Sort: `row` (fixed).
     */
    public function rows(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            'status' => ['sometimes', 'string'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $batch = $this->find($request, $context);
        $statuses = Input::oneOf('status', $query['status'] ?? null, array_column(BatchRowStatus::cases(), 'value'));

        $rows = BatchRow::query()
            ->where('batch_import_id', $batch->id)
            ->when($statuses !== [], fn ($rows) => $rows->whereIn('status', $statuses));

        [$page, $next] = CursorPaginator::paginate(
            $rows,
            'row_no',
            'id',
            false,
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            "batch_rows|{$batch->id}|".implode(',', $statuses),
            fn (BatchRow $row) => $row->row_no,
            fn (BatchRow $row) => $row->id,
        );

        return $this->page($this->resource->rows($batch, $page), $next);
    }

    /**
     * `POST /batches/{batch_id}/schedule`: every row that is ready becomes
     * a scheduled post. Answers at once; `GET /batches/{batch_id}` says how
     * far it is. Safe to call again while it runs.
     */
    public function schedule(Request $request, ScheduleBatch $action): JsonResponse
    {
        Input::body($request, []);

        $context = $this->context($request);
        $context->requireLive('schedule a batch: a batch makes real posts');

        $batch = $action->handle($context->actor, $this->find($request, $context));

        return response()->json($this->resource->batch($batch->setRelation('team', $context->team), $this->access($context)));
    }

    /**
     * `DELETE /batches/{batch_id}`. The posts it already made stay.
     */
    public function destroy(Request $request, DeleteBatch $action): Response
    {
        $context = $this->context($request);
        $context->requireLive('delete a batch');

        $action->handle($context->actor, $this->find($request, $context));

        return response()->noContent();
    }

    /**
     * One row of the request as App\Batch\RowData takes it. A time with
     * a zone is turned into the day and the time of day in the batch's
     * timezone, which is how a row keeps it.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function row(array $row, int $index, string $timezone): array
    {
        $data = array_intersect_key($row, array_flip(['text', 'date', 'time', 'post_type', 'title', 'link']));

        if (($row['scheduled_at'] ?? null) !== null) {
            if (($row['date'] ?? null) !== null || ($row['time'] ?? null) !== null) {
                throw Problem::invalid("rows[{$index}].scheduled_at", 'mutually_exclusive', 'Send `scheduled_at`, or `date` and `time`.');
            }

            $at = Input::timestamp("rows[{$index}].scheduled_at", $row['scheduled_at'])->setTimezone($timezone);

            $data['date'] = $at->format('Y-m-d');
            $data['time'] = $at->format('H:i');
        }

        if (array_key_exists('channel_ids', $row)) {
            $data['channel_ids'] = self::ids(PublicId::CHANNEL, $row['channel_ids'], "rows[{$index}].channel_ids", 'Channel does not exist in this workspace.');
        }

        $media = [
            ...self::ids(PublicId::MEDIA, $row['media_ids'] ?? [], "rows[{$index}].media_ids", 'Media does not exist in this workspace.'),
            ...array_values($row['media_urls'] ?? []),
        ];

        if ($media !== []) {
            $data['media'] = $media;
        }

        return $data;
    }

    /**
     * Public IDs as record IDs. Whether they exist in the workspace is
     * checked by the batch itself, per row.
     *
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function ids(string $prefix, array $values, string $field, string $message): array
    {
        $ids = [];

        foreach (array_values($values) as $index => $value) {
            $ids[] = PublicId::uuid($prefix, $value) ?? throw Problem::invalid("{$field}[{$index}]", 'unknown_reference', $message);
        }

        return $ids;
    }

    private function access(ApiContext $context): BatchAccess
    {
        return BatchAccess::for($context->actor, $context->team);
    }

    /**
     * The batch in the path, looked up inside the key's workspace. A batch
     * the key's member may not open does not exist for the key.
     */
    private function find(Request $request, ApiContext $context): BatchImport
    {
        $id = $this->id($request, 'batch', PublicId::BATCH, 'batch');

        $batch = BatchImport::query()->where('team_id', $context->team->id)->find($id);

        if ($batch === null || ! $this->access($context)->canOpen($batch->setRelation('team', $context->team))) {
            throw Problem::notFound('batch', $request->route('batch'));
        }

        return $batch;
    }
}
