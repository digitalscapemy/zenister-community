<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One weekly time slot of a channel's queue: a weekday and a wall clock
 * time, read in the workspace's timezone.
 *
 * @property string $id
 * @property int $team_id
 * @property string $channel_id
 * @property int $weekday 1 (Monday) to 7 (Sunday)
 * @property string $local_time "HH:MM"
 * @property bool $active
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Channel $channel
 */
#[Fillable(['team_id', 'channel_id', 'weekday', 'local_time', 'active'])]
class QueueSlot extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'active' => true,
    ];

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
            'active' => 'boolean',
        ];
    }
}
