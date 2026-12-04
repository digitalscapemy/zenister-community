<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The tokens of one channel, encrypted at rest with APP_KEY. Deleted when
 * the channel is disconnected.
 *
 * Channels connected from one sign-in can hold the same tokens; those rows
 * share a `grant_key` and are refreshed together (ChannelContexts).
 *
 * @property string $channel_id
 * @property string|null $access_token
 * @property string|null $refresh_token
 * @property array<string, mixed>|null $extra
 * @property Carbon|null $expires_at
 * @property Carbon|null $refresh_expires_at
 * @property bool $refreshable
 * @property Carbon|null $next_refresh_at
 * @property string|null $grant_key
 * @property int $version
 * @property int $refresh_failures
 * @property string|null $last_refresh_error
 * @property Carbon|null $last_refreshed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Channel $channel
 */
#[Fillable([
    'channel_id',
    'access_token',
    'refresh_token',
    'extra',
    'expires_at',
    'refresh_expires_at',
    'refreshable',
    'next_refresh_at',
    'grant_key',
    'version',
    'refresh_failures',
    'last_refresh_error',
    'last_refreshed_at',
])]
#[Hidden(['access_token', 'refresh_token', 'extra'])]
class ChannelCredential extends Model
{
    protected $primaryKey = 'channel_id';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'refreshable' => false,
        'version' => 1,
        'refresh_failures' => 0,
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
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'extra' => 'encrypted:array',
            'expires_at' => 'datetime',
            'refresh_expires_at' => 'datetime',
            'refreshable' => 'boolean',
            'next_refresh_at' => 'datetime',
            'last_refreshed_at' => 'datetime',
        ];
    }
}
