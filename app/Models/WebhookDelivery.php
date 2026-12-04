<?php

namespace App\Models;

use App\Enums\WebhookDeliveryStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One event for one endpoint: the log entry and the retry queue in one
 * row. `payload` is the body exactly as it is sent, so a resend is the
 * same bytes. See docs/API.md section 5.5.
 *
 * @property string $id
 * @property int $team_id
 * @property string $webhook_endpoint_id
 * @property string $event_id
 * @property string $event_type
 * @property string $payload
 * @property string $trigger
 * @property WebhookDeliveryStatus $status
 * @property int $attempts
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $lease_expires_at
 * @property int|null $response_status
 * @property string|null $response_excerpt
 * @property string|null $error
 * @property int|null $duration_ms
 * @property CarbonImmutable|null $last_attempt_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read WebhookEndpoint $endpoint
 */
#[Fillable([
    'team_id',
    'webhook_endpoint_id',
    'event_id',
    'event_type',
    'payload',
    'trigger',
    'status',
    'next_attempt_at',
])]
class WebhookDelivery extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    /** Sent because the event happened. */
    public const TRIGGER_EVENT = 'event';

    /** "Send test event": one attempt, right away, never retried. */
    public const TRIGGER_TEST = 'test';

    /** "Resend" of an earlier delivery. */
    public const TRIGGER_REDELIVERY = 'redelivery';

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'trigger' => self::TRIGGER_EVENT,
        'status' => WebhookDeliveryStatus::Pending->value,
        'attempts' => 0,
    ];

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'webhook_endpoint_id');
    }

    public function isTest(): bool
    {
        return $this->trigger === self::TRIGGER_TEST;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => WebhookDeliveryStatus::class,
            'attempts' => 'integer',
            'response_status' => 'integer',
            'duration_ms' => 'integer',
            'next_attempt_at' => 'immutable_datetime',
            'lease_expires_at' => 'immutable_datetime',
            'last_attempt_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }
}
