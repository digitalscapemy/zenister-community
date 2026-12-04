<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One run of the engine for a target: the history behind "Details".
 * Append only. See docs/DATA-MODEL.md, `publish_attempts`.
 *
 * @property string $id
 * @property int $team_id
 * @property string $post_target_id
 * @property int $attempt_no
 * @property string $trigger
 * @property string|null $outcome
 * @property string|null $error_kind
 * @property string|null $error_code
 * @property string|null $error_message
 * @property int|null $http_status
 * @property string|null $worker
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 * @property-read PostTarget $target
 */
#[Fillable([
    'team_id',
    'post_target_id',
    'attempt_no',
    'trigger',
    'outcome',
    'error_kind',
    'error_code',
    'error_message',
    'http_status',
    'worker',
    'started_at',
    'finished_at',
])]
class PublishAttempt extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const PUBLISHED = 'published';

    public const WAITING = 'waiting';

    public const RETRY = 'retry';

    public const HELD = 'held';

    public const FAILED = 'failed';

    public const LOST_LEASE = 'lost_lease';

    /** A lost upload session: the checkpoint was cut back and the plan runs again from an earlier step. */
    public const RESTARTED = 'restarted';

    public $timestamps = false;

    /**
     * @return BelongsTo<PostTarget, $this>
     */
    public function target(): BelongsTo
    {
        return $this->belongsTo(PostTarget::class, 'post_target_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempt_no' => 'integer',
            'http_status' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
