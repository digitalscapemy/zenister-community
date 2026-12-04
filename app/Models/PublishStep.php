<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The checkpoint of one publishing step of a target. This is what keeps a
 * resumed publish from posting twice: `started` is committed before the
 * platform is called and `succeeded` after. See docs/ARCHITECTURE.md
 * section 5.3.
 *
 * @property string $id
 * @property int $team_id
 * @property string $post_target_id
 * @property string $step_key
 * @property int $seq
 * @property bool $repeatable
 * @property string $status
 * @property array<string, mixed>|null $result
 * @property int $attempt_no
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 */
#[Fillable([
    'team_id',
    'post_target_id',
    'step_key',
    'seq',
    'repeatable',
    'status',
    'result',
    'attempt_no',
    'started_at',
    'finished_at',
])]
class PublishStep extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    /** The platform was (or is about to be) called and no answer is recorded yet. */
    public const STARTED = 'started';

    /** The platform is still processing; the same step runs again later. */
    public const WAITING = 'waiting';

    public const SUCCEEDED = 'succeeded';

    /** The platform answered with an error: the step did not happen. */
    public const FAILED = 'failed';

    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'repeatable' => 'boolean',
            'result' => 'array',
            'attempt_no' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
