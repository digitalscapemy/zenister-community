<?php

namespace App\Models;

use App\Flows\RunStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One run of a flow: what set it off, how each action went, and, while an
 * action waits, when it carries on. Written by App\Flows\FlowEngine and
 * App\Flows\FlowRunner only.
 *
 * `context` is `{type, key, summary, variables, facts, refs}` (see
 * App\Flows\TriggerContext). `steps` has one entry per action:
 * `{type, status, output, error: {code, message}|null, wait_until,
 * started_at, finished_at}` with status pending | waiting | running |
 * succeeded | failed.
 *
 * @property string $id
 * @property int $team_id
 * @property string $flow_id
 * @property int $flow_version
 * @property string $trigger_key
 * @property string|null $subject_key
 * @property int $depth
 * @property RunStatus $status
 * @property array<string, mixed> $context
 * @property list<array<string, mixed>> $actions
 * @property list<array<string, mixed>>|null $steps
 * @property int $current_step
 * @property bool $is_test
 * @property bool $dry_run
 * @property CarbonImmutable|null $admitted_at
 * @property int $retries
 * @property CarbonImmutable|null $resume_at
 * @property CarbonImmutable|null $lease_expires_at
 * @property string|null $error
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Flow $flow
 * @property-read Team $team
 */
class FlowRun extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_test' => false,
        'dry_run' => false,
        'retries' => 0,
    ];

    /**
     * @return BelongsTo<Flow, $this>
     */
    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RunStatus::class,
            'context' => 'array',
            'actions' => 'array',
            'steps' => 'array',
            'flow_version' => 'integer',
            'depth' => 'integer',
            'current_step' => 'integer',
            'is_test' => 'boolean',
            'dry_run' => 'boolean',
            'admitted_at' => 'datetime',
            'retries' => 'integer',
            'resume_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
