<?php

namespace App\Models;

use App\Audit\AuditActor;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One audit entry. Write them with App\Audit\Audit, never directly; they
 * cannot be changed or removed afterwards.
 *
 * @property string $id
 * @property int|null $team_id
 * @property AuditActor $actor_type
 * @property int|null $actor_id The member who acted, or whom the key, connected app or flow acts as.
 * @property string|null $via_id The API key, OAuth client or flow that acted (see AuditActor); null for a person, /admin and the system.
 * @property string|null $via_name
 * @property int|null $impersonator_id
 * @property string $action
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string|null $summary
 * @property array<string, mixed>|null $changes
 * @property string|null $ip
 * @property string|null $user_agent
 * @property string|null $request_id
 * @property Carbon|null $created_at
 * @property-read User|null $actor
 * @property-read Team|null $team
 */
#[Fillable(['team_id', 'actor_type', 'actor_id', 'via_id', 'via_name', 'impersonator_id', 'action', 'subject_type', 'subject_id', 'summary', 'changes', 'ip', 'user_agent', 'request_id'])]
class AuditLog extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * Bootstrap the model and its traits.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::updating(fn () => throw new LogicException('Audit entries cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Audit entries cannot be deleted.'));
    }

    /**
     * Get the user who did it. Null for system actions and deleted accounts.
     *
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * Get the workspace it happened in. Null for platform-level actions.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class)->withTrashed();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'actor_type' => AuditActor::class,
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
