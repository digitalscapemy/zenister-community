<?php

namespace App\Http\Controllers\Posts;

use App\Actions\Batch\AddBatchRows;
use App\Actions\Batch\CreateBatch;
use App\Actions\Batch\DeleteBatch;
use App\Actions\Batch\DeleteBatchRows;
use App\Actions\Batch\ScheduleBatch;
use App\Actions\Batch\UpdateBatch;
use App\Actions\Batch\UpdateBatchRows;
use App\Batch\BatchAccess;
use App\Batch\BatchCsv;
use App\Batch\BatchPresenter;
use App\Batch\RowData;
use App\Enums\BatchRowStatus;
use App\Enums\BatchStatus;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\BatchImport;
use App\Models\BatchRow;
use App\Models\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Batch mode, under `/{workspace}/batches`: JSON for the Batch screen.
 *
 * Every lookup is inside the workspace in the URL; who may do what is
 * decided by the actions in App\Actions\Batch (App\Batch\BatchAccess).
 */
class BatchController extends Controller
{
    private const UUID = '/^[0-9a-f-]{36}$/i';

    public function __construct(private BatchPresenter $presenter) {}

    /**
     * The batches this member can open, newest first.
     */
    public function index(Request $request): JsonResponse
    {
        $team = $this->team($request);
        $access = BatchAccess::for($request->user(), $team);
        $access->authorize($access->canCreate());

        $batches = BatchImport::query()
            ->where('team_id', $team->id)
            ->when(! $request->user()->hasTeamPermission($team, TeamPermission::ManageAnyDraft), fn ($query) => $query->where('created_by', $request->user()->id))
            ->with('author')
            ->latest()
            ->limit(20)
            ->get();

        return response()->json([
            'data' => $batches->map(fn (BatchImport $batch) => $this->presenter->batch($batch->setRelation('team', $team), $access))->values(),
        ]);
    }

    /**
     * The CSV to start from.
     */
    public function template(Request $request): Response
    {
        $access = BatchAccess::for($request->user(), $this->team($request));
        $access->authorize($access->canCreate());

        return response(BatchCsv::template(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="zenister-batch-template.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Start a batch: empty, or from CSV text (a file or a paste).
     */
    public function store(Request $request, CreateBatch $action): JsonResponse
    {
        $input = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'source' => ['sometimes', Rule::in(['csv', 'paste', 'grid'])],
            'csv' => ['sometimes', 'nullable', 'string', 'max:'.BatchImport::MAX_CSV_BYTES],
            'blank' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'channel_ids' => ['sometimes', 'array', 'max:50'],
            'channel_ids.*' => ['uuid'],
        ]);

        $team = $this->team($request);
        $result = $action->handle($request->user(), $team, $input);

        return response()->json([
            'batch' => $this->present($request, $result['batch']),
            'import' => $result['import'],
        ], Response::HTTP_CREATED);
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json(['batch' => $this->present($request, $this->batch($request))]);
    }

    /**
     * Rename, or change the timezone or the default channels (the rows are
     * checked again).
     */
    public function update(Request $request, UpdateBatch $action): JsonResponse
    {
        $input = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'timezone' => ['sometimes', 'timezone:all'],
            'channel_ids' => ['sometimes', 'array', 'max:50'],
            'channel_ids.*' => ['uuid'],
            // {channel id: {post_type, options}}; tidied by App\Batch\ChannelDefaults.
            'channel_options' => ['sometimes', 'array', 'max:50'],
        ]);

        $batch = $action->handle($request->user(), $this->batch($request), $input);

        return response()->json(['batch' => $this->present($request, $batch)]);
    }

    public function destroy(Request $request, DeleteBatch $action): Response
    {
        $action->handle($request->user(), $this->batch($request));

        return response()->noContent();
    }

    /**
     * The rows, in order, a page at a time: `after` is the last row number
     * the screen already has.
     */
    public function rows(Request $request): JsonResponse
    {
        $batch = $this->batch($request);

        $input = $request->validate([
            'after' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'status' => ['sometimes', 'nullable', Rule::enum(BatchRowStatus::class)],
        ]);

        $limit = (int) ($input['limit'] ?? 500);

        $rows = BatchRow::query()
            ->where('batch_import_id', $batch->id)
            ->where('row_no', '>', (int) ($input['after'] ?? 0))
            ->when(isset($input['status']), fn ($query) => $query->where('status', $input['status']))
            ->orderBy('row_no')
            ->limit($limit + 1)
            ->get();

        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $this->presenter->rows($batch, $rows),
            'next_after' => $more ? $rows->last()?->row_no : null,
        ]);
    }

    /**
     * Add rows: CSV text, or a number of empty rows.
     */
    public function addRows(Request $request, AddBatchRows $action): JsonResponse
    {
        $input = $request->validate([
            'csv' => ['sometimes', 'nullable', 'string', 'max:'.BatchImport::MAX_CSV_BYTES],
            'blank' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $batch = $this->batch($request);
        $import = $action->handle($request->user(), $batch, ['csv' => $input['csv'] ?? null, 'blank' => $input['blank'] ?? null]);

        return response()->json([
            'batch' => $this->present($request, $batch->refresh()),
            'import' => $import,
        ], Response::HTTP_CREATED);
    }

    /**
     * Change one row, or the same fields of many (`ids`), or of all (`all`).
     */
    public function updateRows(Request $request, UpdateBatchRows $action): JsonResponse
    {
        $input = $request->validate([
            'ids' => ['required_without:all', 'array', 'min:1', 'max:'.BatchImport::MAX_ROWS],
            'ids.*' => ['uuid'],
            'all' => ['sometimes', 'boolean'],
            'changes' => ['required', 'array'],
            'changes.text' => ['sometimes', 'nullable', 'string', 'max:'.RowData::MAX_TEXT],
            'changes.date' => ['sometimes', 'nullable', 'string', 'max:40'],
            'changes.time' => ['sometimes', 'nullable', 'string', 'max:40'],
            'changes.channel_ids' => ['sometimes', 'array', 'max:50'],
            'changes.channel_ids.*' => ['uuid'],
            'changes.media' => ['sometimes', 'array', 'max:'.(RowData::MAX_MEDIA + 1)],
            'changes.media.*' => ['string', 'max:2000'],
            'changes.post_type' => ['sometimes', 'nullable', 'string', 'max:50'],
            'changes.title' => ['sometimes', 'nullable', 'string', 'max:500'],
            'changes.link' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $batch = $this->batch($request);
        $ids = ($input['all'] ?? false) ? null : array_values($input['ids'] ?? []);

        $action->handle($request->user(), $batch, $ids, $input['changes']);

        // A handful of rows come straight back; after a larger change the screen reads the rows again.
        $rows = $ids !== null && count($ids) <= 200
            ? BatchRow::query()->where('batch_import_id', $batch->id)->whereIn('id', $ids)->orderBy('row_no')->get()
            : null;

        return response()->json([
            'batch' => $this->present($request, $batch->refresh()),
            'rows' => $rows === null ? null : $this->presenter->rows($batch, $rows),
        ]);
    }

    public function deleteRows(Request $request, DeleteBatchRows $action): JsonResponse
    {
        $input = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.BatchImport::MAX_ROWS],
            'ids.*' => ['uuid'],
        ]);

        $batch = $this->batch($request);
        $deleted = $action->handle($request->user(), $batch, array_values($input['ids']));

        return response()->json(['batch' => $this->present($request, $batch->refresh()), 'deleted' => $deleted]);
    }

    /**
     * Schedule every row that is ready. Answers at once; the posts are
     * created by a job, and `show` says how far it is.
     */
    public function schedule(Request $request, ScheduleBatch $action): JsonResponse
    {
        $batch = $action->handle($request->user(), $this->batch($request));

        return response()->json(['batch' => $this->present($request, $batch)], Response::HTTP_ACCEPTED);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Request $request, BatchImport $batch): array
    {
        $team = $this->team($request);
        $batch->setRelation('team', $team);

        // While a run is going the screen asks every second or two: keep that answer light.
        return $this->presenter->batch($batch, BatchAccess::for($request->user(), $team), withQuota: $batch->status !== BatchStatus::Scheduling);
    }

    private function team(Request $request): Team
    {
        // EnsureTeamMembership has made the workspace in the URL the current one.
        return $request->user()->currentTeam ?? abort(403);
    }

    /**
     * The batch in the URL, looked up inside the current workspace (never
     * by route model binding), and only for a member who may open it.
     */
    private function batch(Request $request): BatchImport
    {
        $team = $this->team($request);
        $id = $request->route('batch');
        abort_unless(is_string($id) && preg_match(self::UUID, $id) === 1, 404);

        $batch = BatchImport::query()->where('team_id', $team->id)->findOrFail($id);
        $batch->setRelation('team', $team);

        $access = BatchAccess::for($request->user(), $team);
        $access->authorize($access->canOpen($batch));

        return $batch;
    }
}
