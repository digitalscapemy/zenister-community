<?php

namespace App\Mcp\Support;

use App\Batch\BatchAccess;
use App\Batch\BatchPresenter;
use App\Enums\BatchRowStatus;
use App\Mcp\McpContext;
use App\Models\BatchImport;
use App\Models\BatchRow;
use Illuminate\Support\Str;

/**
 * A batch as the batch tools answer with it: where it stands, how many
 * rows are ready, and the first rows that need fixing with what is wrong.
 */
final class BatchSummary
{
    /** Rows with a problem included in an answer (docs/API.md section 6.3). */
    public const PROBLEM_ROWS = 20;

    /**
     * @return array<string, mixed>
     */
    public static function present(McpContext $context, BatchImport $batch): array
    {
        $batch->setRelation('team', $context->team);

        $presenter = app(BatchPresenter::class);
        $row = $presenter->batch($batch, BatchAccess::for($context->user, $context->team));

        $problems = BatchRow::query()
            ->where('batch_import_id', $batch->id)
            ->whereIn('status', [BatchRowStatus::Invalid->value, BatchRowStatus::Failed->value])
            ->orderBy('row_no')
            ->limit(self::PROBLEM_ROWS)
            ->get();

        return [
            'id' => $batch->id,
            'name' => $row['name'],
            'status' => $row['status'],
            'timezone' => $row['timezone'],
            'counts' => $row['counts'],
            'progress' => $row['progress'],
            'error' => $row['error'],
            'problem_rows' => array_map(fn (array $problem) => [
                'row' => $problem['row_no'],
                'status' => $problem['status'],
                'text' => Str::limit($problem['text'], 80),
                'issues' => array_map(fn (array $issue) => [
                    'code' => $issue['code'] ?? null,
                    'field' => $issue['field'] ?? null,
                    'message' => $issue['message'] ?? '',
                    'channel_id' => $issue['channel_id'] ?? null,
                ], $problem['issues']),
            ], $presenter->rows($batch, $problems)),
        ];
    }

    /**
     * The batch an agent named, when the member may open it.
     *
     * @throws ToolError not_found
     */
    public static function find(McpContext $context, mixed $id): BatchImport
    {
        $batch = is_string($id) && Str::isUuid($id)
            ? BatchImport::query()->where('team_id', $context->team->id)->find(strtolower($id))
            : null;

        if ($batch === null || ! BatchAccess::for($context->user, $context->team)->canOpen($batch->setRelation('team', $context->team))) {
            throw new ToolError('not_found', 'No batch with that batch_id exists in this workspace.', 404);
        }

        return $batch;
    }
}
