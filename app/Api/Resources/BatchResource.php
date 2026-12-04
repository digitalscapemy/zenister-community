<?php

namespace App\Api\Resources;

use App\Api\ApiTime;
use App\Api\PublicId;
use App\Batch\BatchAccess;
use App\Batch\BatchPresenter;
use App\Models\BatchImport;
use App\Models\BatchRow;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Throwable;

/**
 * The Batch object and its rows (docs/API.md section 4.7), built from
 * App\Batch\BatchPresenter, the shape the Batch screen uses. This class
 * only renames IDs, writes times with a `Z` and leaves out what only the
 * screen needs.
 *
 * A batch is the app's own: rows are written and checked first, and become
 * posts when the batch is scheduled. A row's day and time are wall clock
 * values in the batch's timezone.
 */
class BatchResource
{
    public function __construct(private BatchPresenter $presenter) {}

    /**
     * @return array<string, mixed>
     */
    public function batch(BatchImport $batch, BatchAccess $access): array
    {
        $row = $this->presenter->batch($batch, $access);

        return [
            'id' => PublicId::encode(PublicId::BATCH, $batch->id),
            'name' => $row['name'],
            'source' => $row['source'],
            'status' => $row['status'],
            'timezone' => $row['timezone'],
            'default_channel_ids' => array_map(fn (string $id) => PublicId::encode(PublicId::CHANNEL, $id), $row['default_channel_ids']),
            'counts' => $row['counts'],
            'progress' => $row['progress'],
            'error' => $row['error'],
            'max_rows' => $row['max_rows'],
            'started_at' => ApiTime::format($batch->started_at),
            'completed_at' => ApiTime::format($batch->completed_at),
            'created_at' => ApiTime::format($batch->created_at),
            'updated_at' => ApiTime::format($batch->updated_at),
        ];
    }

    /**
     * @param  iterable<BatchRow>  $rows  Rows of one batch.
     * @return list<array<string, mixed>>
     */
    public function rows(BatchImport $batch, iterable $rows): array
    {
        return array_map(fn (array $row) => [
            'row' => $row['row_no'],
            'status' => $row['status'],
            'text' => $row['text'],
            'date' => $row['date'],
            'time' => $row['time'],
            // The instant the row's day and time mean in the batch's timezone; null until both read.
            'scheduled_at' => self::instant($row['date'], $row['time'], $batch->timezone),
            'channel_ids' => array_map(fn (string $id) => PublicId::encode(PublicId::CHANNEL, $id), $row['channel_ids']),
            'unmatched_channels' => $row['unmatched_channels'],
            'media' => array_map(fn (array $entry) => $entry['kind'] === 'file'
                ? ['media_id' => PublicId::encode(PublicId::MEDIA, mb_strtolower($entry['value'])), 'url' => null]
                : ['media_id' => null, 'url' => $entry['value']], $row['media']),
            'post_type' => $row['post_type'] === '' ? null : $row['post_type'],
            'title' => $row['title'] === '' ? null : $row['title'],
            'link' => $row['link'] === '' ? null : $row['link'],
            'issues' => array_map(fn (array $issue) => [
                'channel_id' => PublicId::encode(PublicId::CHANNEL, $issue['channel_id'] ?? null),
                'severity' => $issue['severity'] ?? 'error',
                'code' => $issue['code'] ?? 'invalid_value',
                'field' => $issue['field'] ?? null,
                'message' => $issue['message'] ?? '',
            ], $row['issues']),
            'post_id' => PublicId::encode(PublicId::POST, $row['post_id']),
        ], $this->presenter->rows($batch, $rows));
    }

    private static function instant(string $date, string $time, string $timezone): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || preg_match('/^\d{2}:\d{2}$/', $time) !== 1) {
            return null;
        }

        try {
            return ApiTime::format(new CarbonImmutable("{$date} {$time}", new DateTimeZone($timezone)));
        } catch (Throwable) {
            return null;
        }
    }
}
