<?php

namespace App\Models;

use App\Enums\BatchRowStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of a batch: one post to be. `data` is what the person typed (see
 * App\Batch\RowData for its shape), `issues` what is wrong with it, and
 * `post_id` the post it became once scheduled.
 *
 * @property string $id
 * @property int $team_id
 * @property string $batch_import_id
 * @property int $row_no
 * @property BatchRowStatus $status
 * @property array<string, mixed> $data
 * @property list<array{severity: string, code: string, field: string, message: string, channel_id: string|null}>|null $issues
 * @property string|null $post_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read BatchImport $batch
 * @property-read Post|null $post
 */
#[Fillable(['team_id', 'batch_import_id', 'row_no', 'status', 'data', 'issues', 'post_id'])]
class BatchRow extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    /**
     * @return BelongsTo<BatchImport, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(BatchImport::class, 'batch_import_id');
    }

    /**
     * @return BelongsTo<Post, $this>
     */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BatchRowStatus::class,
            'data' => 'array',
            'issues' => 'array',
            'row_no' => 'integer',
        ];
    }
}
