<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where the insights sync of one channel stands. One row per channel,
 * written by App\Actions\Insights\SyncChannelInsights.
 *
 * @property string $channel_id
 * @property int $team_id
 * @property string $platform
 * @property string $status pending | ok | failed | rate_limited | missing_scope | reconnect
 * @property CarbonImmutable|null $last_synced_at
 * @property CarbonImmutable|null $last_attempt_at
 * @property CarbonImmutable|null $requested_at
 * @property CarbonImmutable|null $retry_at
 * @property string|null $synced_through The last workspace day written (`Y-m-d`).
 * @property string|null $last_error
 * @property string|null $history_cursor The platform's cursor for the next page of the full history.
 * @property CarbonImmutable|null $history_started_at
 * @property CarbonImmutable|null $history_completed_at Set once the first post of the channel was read.
 * @property CarbonImmutable|null $history_checked_at The last look for new posts.
 * @property string|null $history_error
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Channel|null $channel
 */
#[Fillable(['channel_id', 'team_id', 'platform'])]
class InsightsSyncState extends Model
{
    use BelongsToWorkspace;

    public const PENDING = 'pending';

    public const OK = 'ok';

    public const FAILED = 'failed';

    public const RATE_LIMITED = 'rate_limited';

    public const MISSING_SCOPE = 'missing_scope';

    public const RECONNECT = 'reconnect';

    protected $primaryKey = 'channel_id';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::PENDING,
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
            'last_synced_at' => 'immutable_datetime',
            'last_attempt_at' => 'immutable_datetime',
            'requested_at' => 'immutable_datetime',
            'retry_at' => 'immutable_datetime',
            'history_started_at' => 'immutable_datetime',
            'history_completed_at' => 'immutable_datetime',
            'history_checked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
