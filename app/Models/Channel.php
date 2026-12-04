<?php

namespace App\Models;

use App\Audit\Audit;
use App\Enums\ChannelStatus;
use App\Models\Concerns\BelongsToWorkspace;
use App\Notifications\Channels\ChannelReconnectNotification;
use App\Webhooks\WebhookEvents;
use Database\Factories\ChannelFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A social account connected to a workspace. Holds no secrets: the tokens
 * are in ChannelCredential. The ID stays the same when a channel is
 * reconnected.
 *
 * @property string $id
 * @property int $team_id
 * @property string $platform
 * @property string|null $connector_app_id
 * @property string $external_id
 * @property string $kind
 * @property string $name
 * @property string|null $handle
 * @property string|null $avatar_url
 * @property string|null $profile_url
 * @property ChannelStatus $status
 * @property string|null $status_reason
 * @property list<string>|null $scopes
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $rate_limited_until
 * @property int $consecutive_failures
 * @property Carbon|null $last_published_at
 * @property Carbon|null $last_health_check_at
 * @property string|null $last_health_error
 * @property int $position
 * @property int|null $connected_by
 * @property Carbon|null $disconnected_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 * @property-read ChannelCredential|null $credential
 * @property-read ConnectorApp|null $connectorApp
 * @property-read User|null $connectedBy
 */
#[Fillable([
    'team_id',
    'platform',
    'connector_app_id',
    'external_id',
    'kind',
    'name',
    'handle',
    'avatar_url',
    'profile_url',
    'status',
    'status_reason',
    'scopes',
    'metadata',
    'rate_limited_until',
    'consecutive_failures',
    'last_published_at',
    'last_health_check_at',
    'last_health_error',
    'position',
    'connected_by',
    'disconnected_at',
])]
class Channel extends Model
{
    use BelongsToWorkspace;

    /** @use HasFactory<ChannelFactory> */
    use HasFactory, HasUuids;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'kind' => 'profile',
        'status' => ChannelStatus::Active->value,
        'consecutive_failures' => 0,
        'position' => 0,
    ];

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * The channel's tokens. Never eager load this for a list.
     *
     * @return HasOne<ChannelCredential, $this>
     */
    public function credential(): HasOne
    {
        return $this->hasOne(ChannelCredential::class);
    }

    /**
     * The developer app that issued the channel's tokens.
     *
     * @return BelongsTo<ConnectorApp, $this>
     */
    public function connectorApp(): BelongsTo
    {
        return $this->belongsTo(ConnectorApp::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }

    /**
     * Channels that still belong to the workspace (not disconnected).
     *
     * @param  Builder<Channel>  $query
     */
    public function scopeConnected(Builder $query): void
    {
        $query->whereNull('disconnected_at');
    }

    /**
     * Channels a scheduler may publish to right now.
     *
     * @param  Builder<Channel>  $query
     */
    public function scopePublishable(Builder $query): void
    {
        $query->whereNull('disconnected_at')->where('status', ChannelStatus::Active->value);
    }

    /**
     * Whether posts due for this channel must wait (kept scheduled, not
     * failed) until someone reconnects or resumes it.
     */
    public function holdsPublishing(): bool
    {
        return $this->status->holdsPublishing();
    }

    /**
     * Why publishing is on hold: `reconnect_required` or `paused`, or null
     * when it is not.
     */
    public function holdReason(): ?string
    {
        return $this->holdsPublishing() ? $this->status->value : null;
    }

    /**
     * The platform refused the channel's credentials for good. Posts for
     * the channel are held until someone reconnects it.
     */
    public function markReconnectRequired(string $reason, ?string $detail = null): void
    {
        if ($this->status === ChannelStatus::Disconnected) {
            return;
        }

        $already = $this->status === ChannelStatus::ReconnectRequired;

        $this->forceFill([
            'status' => ChannelStatus::ReconnectRequired,
            'status_reason' => $reason,
            'last_health_error' => $detail ?? $this->last_health_error,
        ])->save();

        // Once per incident, and by the system: it is found by a job or a health check, not done by a person.
        if (! $already) {
            Audit::system('channel.reconnect_required', $this, ['platform' => $this->platform, 'reason' => $reason], $this->team, $this->name);

            app(WebhookEvents::class)->channelReconnectRequired($this, $reason);

            rescue(fn () => ChannelReconnectNotification::announce($this));
        }
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ChannelStatus::class,
            'scopes' => 'array',
            'metadata' => 'array',
            'rate_limited_until' => 'datetime',
            'last_published_at' => 'datetime',
            'last_health_check_at' => 'datetime',
            'disconnected_at' => 'datetime',
        ];
    }
}
