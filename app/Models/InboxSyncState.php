<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Where the polling of one channel stands for one kind of conversation:
 * the cursor, when it ran last and when it is due again. The stream
 * `webhook` records that the channel was subscribed to the app's webhook.
 *
 * @property string $id
 * @property string $channel_id
 * @property string $stream
 * @property array<string, mixed>|null $cursor
 * @property Carbon|null $last_synced_at
 * @property Carbon|null $next_sync_at
 * @property int $failures
 * @property string|null $last_error
 * @property string|null $last_error_kind
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Channel $channel
 */
#[Fillable(['channel_id', 'stream', 'cursor', 'last_synced_at', 'next_sync_at', 'failures', 'last_error', 'last_error_kind'])]
class InboxSyncState extends Model
{
    use HasUuids;

    public const WEBHOOK = 'webhook';

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'failures' => 0,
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
            'cursor' => 'array',
            'last_synced_at' => 'datetime',
            'next_sync_at' => 'datetime',
            'failures' => 'integer',
        ];
    }
}
