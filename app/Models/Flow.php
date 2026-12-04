<?php

namespace App\Models;

use App\Flows\ActionType;
use App\Flows\FlowStatus;
use App\Flows\TriggerType;
use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One automation: a trigger, optional conditions, one or more actions.
 * See docs/ARCHITECTURE.md section 7.3.
 *
 * Always look a flow up inside a workspace (`where('team_id', ...)`).
 * Change `status` through App\Actions\Flows\EnableFlow and DisableFlow.
 *
 * @property string $id
 * @property int $team_id
 * @property string $name
 * @property string|null $recipe_key
 * @property FlowStatus $status
 * @property TriggerType $trigger_type
 * @property array<string, mixed>|null $trigger_config
 * @property list<array<string, mixed>>|null $conditions
 * @property list<array<string, mixed>> $actions
 * @property string|null $signing_secret
 * @property int $version
 * @property int $run_count
 * @property CarbonImmutable|null $last_run_at
 * @property string|null $last_run_status
 * @property int $consecutive_failures
 * @property string|null $paused_reason
 * @property int|null $created_by
 * @property int|null $acts_as
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Team $team
 * @property-read User|null $creator
 * @property-read User|null $actsAs
 * @property-read Collection<int, FlowRun> $runs
 */
#[Fillable(['team_id', 'name', 'recipe_key', 'trigger_type', 'trigger_config', 'conditions', 'actions', 'created_by'])]
#[Hidden(['signing_secret'])]
class Flow extends Model
{
    use BelongsToWorkspace;
    use HasUuids, SoftDeletes;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => FlowStatus::Paused->value,
        'version' => 1,
        'run_count' => 0,
        'consecutive_failures' => 0,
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
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The member the flow was told to act as. Who it really acts as, when
     * that member left or lost the right, is App\Flows\FlowActor's call.
     *
     * @return BelongsTo<User, $this>
     */
    public function actsAs(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acts_as');
    }

    /**
     * @return HasMany<FlowRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(FlowRun::class);
    }

    public function isActive(): bool
    {
        return $this->status === FlowStatus::Active;
    }

    /**
     * The action types of the flow, in order.
     *
     * @return list<ActionType>
     */
    public function actionTypes(): array
    {
        $types = [];

        foreach ($this->actions as $action) {
            $type = ActionType::tryFrom((string) ($action['type'] ?? ''));

            if ($type !== null) {
                $types[] = $type;
            }
        }

        return $types;
    }

    /**
     * Whether the trigger or any action is carried out by the Inbox.
     */
    public function needsInbox(): bool
    {
        if ($this->trigger_type->needsInbox()) {
            return true;
        }

        foreach ($this->actionTypes() as $type) {
            if ($type->needsInbox()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => FlowStatus::class,
            'trigger_type' => TriggerType::class,
            'trigger_config' => 'array',
            'conditions' => 'array',
            'actions' => 'array',
            'signing_secret' => 'encrypted',
            'version' => 'integer',
            'run_count' => 'integer',
            'consecutive_failures' => 'integer',
            'acts_as' => 'integer',
            'last_run_at' => 'datetime',
        ];
    }
}
