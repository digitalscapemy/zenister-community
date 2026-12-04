<?php

namespace App\Models;

use App\Enums\BatchRowStatus;
use App\Enums\BatchStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One batch: many posts written in a grid and scheduled in one go. It
 * belongs to a workspace and to the member who started it.
 *
 * Always look a batch up inside a workspace (`where('team_id', ...)`).
 *
 * @property string $id
 * @property int $team_id
 * @property int|null $created_by
 * @property int|null $scheduled_by
 * @property string|null $name
 * @property string $source
 * @property array<string, string>|null $column_map
 * @property array<string, mixed>|null $defaults
 * @property string $timezone
 * @property BatchStatus $status
 * @property int $total_rows
 * @property int $valid_rows
 * @property int $invalid_rows
 * @property int $scheduled_rows
 * @property int $failed_rows
 * @property int $run_rows
 * @property array<string, string>|null $media_map
 * @property string|null $error
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $progress_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Team $team
 * @property-read User|null $author
 * @property-read Collection<int, BatchRow> $rows
 */
#[Fillable([
    'team_id',
    'created_by',
    'scheduled_by',
    'name',
    'source',
    'column_map',
    'defaults',
    'timezone',
    'status',
    'run_rows',
    'media_map',
    'error',
    'started_at',
    'progress_at',
    'completed_at',
])]
class BatchImport extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    /** Most rows one batch may hold. */
    public const MAX_ROWS = 5000;

    /** Longest CSV text accepted in one import, in bytes. */
    public const MAX_CSV_BYTES = 5 * 1024 * 1024;

    /** Seconds without progress after which a scheduling run counts as stalled. */
    public const STALLED_AFTER = 180;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'source' => 'grid',
        'status' => 'ready',
        'total_rows' => 0,
        'valid_rows' => 0,
        'invalid_rows' => 0,
        'scheduled_rows' => 0,
        'failed_rows' => 0,
        'run_rows' => 0,
    ];

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<BatchRow, $this>
     */
    public function rows(): HasMany
    {
        return $this->hasMany(BatchRow::class)->orderBy('row_no');
    }

    /**
     * The channels a row goes to when it names none.
     *
     * @return list<string>
     */
    public function defaultChannelIds(): array
    {
        return array_values(array_filter((array) ($this->defaults['channel_ids'] ?? []), 'is_string'));
    }

    /**
     * How many rows are in each status, straight from the rows.
     *
     * @return array<string, int>
     */
    public function countRows(): array
    {
        $counts = array_fill_keys(array_column(BatchRowStatus::cases(), 'value'), 0);

        $found = BatchRow::query()
            ->where('batch_import_id', $this->id)
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        foreach ($found as $status => $total) {
            $counts[(string) $status] = (int) $total;
        }

        return $counts;
    }

    /**
     * Write the row counts kept on the batch. Call after rows change.
     *
     * @return array<string, int>
     */
    public function syncCounts(): array
    {
        $counts = $this->countRows();

        $this->forceFill([
            'total_rows' => array_sum($counts),
            'valid_rows' => $counts[BatchRowStatus::Valid->value],
            'invalid_rows' => $counts[BatchRowStatus::Invalid->value],
            'scheduled_rows' => $counts[BatchRowStatus::Scheduled->value],
            'failed_rows' => $counts[BatchRowStatus::Failed->value],
        ])->save();

        return $counts;
    }

    /**
     * A scheduling run that has not moved for a while: its job was lost.
     * "Schedule" again picks it up where it stopped.
     */
    public function isStalled(): bool
    {
        $last = $this->progress_at ?? $this->started_at ?? $this->updated_at;

        return $this->status === BatchStatus::Scheduling
            && $last !== null
            && $last->lt(now()->subSeconds(self::STALLED_AFTER));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BatchStatus::class,
            'column_map' => 'array',
            'defaults' => 'array',
            'media_map' => 'array',
            'total_rows' => 'integer',
            'valid_rows' => 'integer',
            'invalid_rows' => 'integer',
            'scheduled_rows' => 'integer',
            'failed_rows' => 'integer',
            'run_rows' => 'integer',
            'started_at' => 'datetime',
            'progress_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
