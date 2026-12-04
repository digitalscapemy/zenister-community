<?php

namespace App\Batch;

use App\Enums\BatchRowStatus;
use App\Enums\BatchStatus;
use App\Models\BatchImport;
use App\Models\BatchRow;
use App\Posts\MediaLibrary;

/**
 * The JSON shape of a batch and of its rows for the Batch screen; mirrored
 * by `resources/js/types/batch.ts`.
 */
class BatchPresenter
{
    public function __construct(
        private MediaLibrary $library,
        private BatchQuota $quota,
    ) {}

    /**
     * @param  bool  $withQuota  Also work out what the ready rows use of the monthly allowance (reads every ready row).
     * @return array<string, mixed>
     */
    public function batch(BatchImport $batch, BatchAccess $access, bool $withQuota = false): array
    {
        $counts = $batch->countRows();
        $queued = $counts[BatchRowStatus::Queued->value];
        $running = in_array($batch->status, [BatchStatus::Scheduling, BatchStatus::Failed], true);

        return [
            'id' => $batch->id,
            'name' => $batch->name,
            'source' => $batch->source,
            'status' => $batch->status->value,
            'status_label' => $batch->status->label(),
            'timezone' => $batch->timezone,
            'default_channel_ids' => $batch->defaultChannelIds(),
            // Platform options every row uses for a channel: {channel id: {post_type, options}}.
            'channel_options' => (object) array_map(
                fn (array $entry) => ['post_type' => $entry['post_type'], 'options' => (object) $entry['options']],
                ChannelDefaults::of($batch->defaults),
            ),
            'columns' => (object) ($batch->column_map ?? []),
            'counts' => [
                'total' => array_sum($counts),
                'valid' => $counts[BatchRowStatus::Valid->value],
                'invalid' => $counts[BatchRowStatus::Invalid->value],
                'queued' => $queued,
                'scheduled' => $counts[BatchRowStatus::Scheduled->value],
                'failed' => $counts[BatchRowStatus::Failed->value],
            ],
            // The scheduling run that is going, or the one that stopped.
            'progress' => $running ? [
                'total' => max($batch->run_rows, $queued),
                'done' => max(0, $batch->run_rows - $queued),
                'stalled' => $batch->isStalled(),
            ] : null,
            'error' => $batch->error,
            'quota' => $withQuota ? $this->quota->estimate($batch) : null,
            'author' => $batch->author === null ? null : ['id' => $batch->author->id, 'name' => $batch->author->name],
            'can' => [
                'edit' => $access->canEdit($batch),
                'schedule' => $access->canSchedule($batch),
            ],
            'max_rows' => BatchImport::MAX_ROWS,
            'started_at' => $batch->started_at?->toIso8601String(),
            'completed_at' => $batch->completed_at?->toIso8601String(),
            'created_at' => $batch->created_at?->toIso8601String(),
            'updated_at' => $batch->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  iterable<BatchRow>  $rows  Rows of one batch.
     * @return list<array<string, mixed>>
     */
    public function rows(BatchImport $batch, iterable $rows): array
    {
        $rows = collect($rows)->values();
        $ids = [];

        foreach ($rows as $row) {
            foreach ((array) ($row->data['media'] ?? []) as $entry) {
                $id = is_string($entry) ? ($batch->media_map[$entry] ?? $entry) : '';

                if (RowData::isMediaId($id)) {
                    $ids[mb_strtolower($id)] = true;
                }
            }
        }

        // Every file of every row in one lookup, inside the workspace.
        $files = $ids === [] ? [] : $this->library->find($batch->team_id, array_map('strval', array_keys($ids)));
        $data = [];

        foreach ($rows as $row) {
            $fields = RowData::merge($row->data, []);
            $media = [];

            foreach ($fields['media'] as $entry) {
                $id = mb_strtolower($batch->media_map[$entry] ?? $entry);
                $isFile = RowData::isMediaId($id);

                $media[] = [
                    'value' => $entry,
                    'kind' => RowData::isMediaId($entry) ? 'file' : 'link',
                    // Null for a link that is not imported yet, and for a file that is gone.
                    'file' => $isFile && isset($files[$id]) ? $files[$id]->toArray() : null,
                ];
            }

            $data[] = [
                'id' => $row->id,
                'row_no' => $row->row_no,
                'status' => $row->status->value,
                'text' => $fields['text'],
                'date' => $fields['date'],
                'time' => $fields['time'],
                'channel_ids' => $fields['channel_ids'],
                'unmatched_channels' => $fields['unmatched_channels'],
                'media' => $media,
                'post_type' => $fields['post_type'],
                'title' => $fields['title'],
                'link' => $fields['link'],
                'issues' => $row->issues ?? [],
                'post_id' => $row->post_id,
            ];
        }

        return $data;
    }
}
