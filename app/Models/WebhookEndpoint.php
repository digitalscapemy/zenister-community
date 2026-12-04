<?php

namespace App\Models;

use App\Enums\WebhookEndpointStatus;
use App\Models\Concerns\BelongsToWorkspace;
use App\Webhooks\WebhookEventType;
use Carbon\CarbonImmutable;
use Database\Factories\WebhookEndpointFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A URL of a customer that events of one workspace are sent to. See
 * docs/API.md sections 4.14 and 5.
 *
 * The secret is stored encrypted and shown once, when it is made or
 * rotated. Always look an endpoint up inside a workspace
 * (`where('team_id', ...)`).
 *
 * @property string $id
 * @property int $team_id
 * @property string $url
 * @property string|null $description
 * @property string $secret
 * @property string|null $previous_secret
 * @property CarbonImmutable|null $previous_secret_expires_at
 * @property list<string> $events
 * @property list<string>|null $channel_ids
 * @property bool $livemode False = a test endpoint: it only hears about objects made with a test API key.
 * @property WebhookEndpointStatus $status
 * @property string|null $disabled_reason
 * @property int $consecutive_failures
 * @property CarbonImmutable|null $failing_since
 * @property CarbonImmutable|null $warned_at
 * @property CarbonImmutable|null $last_success_at
 * @property CarbonImmutable|null $last_failure_at
 * @property int|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Team $team
 * @property-read Collection<int, WebhookDelivery> $deliveries
 */
#[Fillable([
    'team_id',
    'url',
    'description',
    'events',
    'channel_ids',
    'livemode',
    'created_by',
])]
#[Hidden(['secret', 'previous_secret'])]
class WebhookEndpoint extends Model
{
    use BelongsToWorkspace;

    /** @use HasFactory<WebhookEndpointFactory> */
    use HasFactory, HasUuids;

    public const DISABLED_CONSECUTIVE_FAILURES = 'consecutive_failures';

    public const DISABLED_GONE = 'gone';

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => WebhookEndpointStatus::Enabled->value,
        'consecutive_failures' => 0,
        'livemode' => true,
    ];

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    public function isEnabled(): bool
    {
        return $this->status === WebhookEndpointStatus::Enabled;
    }

    /**
     * The address without its query string, for logs and emails: a query
     * string is where people put tokens.
     */
    public function displayUrl(): string
    {
        return strtok($this->url, '?') ?: $this->url;
    }

    /**
     * Whether the endpoint asked for this event.
     */
    public function subscribesTo(WebhookEventType|string $type): bool
    {
        $name = $type instanceof WebhookEventType ? $type->value : $type;

        return in_array(WebhookEventType::ALL, $this->events, true) || in_array($name, $this->events, true);
    }

    /**
     * Whether an event about these channels passes the endpoint's channel
     * filter. An endpoint without a filter gets everything, and so does an
     * event that is not about a channel.
     *
     * @param  list<string>  $channelIds
     */
    public function wantsChannels(array $channelIds): bool
    {
        if ($this->channel_ids === null || $channelIds === []) {
            return true;
        }

        return array_intersect($this->channel_ids, $channelIds) !== [];
    }

    /**
     * The secrets a delivery is signed with right now: the current one,
     * and for 24 hours after a rotation the one before it.
     *
     * @return list<string>
     */
    public function signingSecrets(): array
    {
        $secrets = [$this->secret];

        if ($this->previous_secret !== null && $this->previous_secret_expires_at?->isFuture()) {
            $secrets[] = $this->previous_secret;
        }

        return $secrets;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'previous_secret' => 'encrypted',
            'previous_secret_expires_at' => 'immutable_datetime',
            'events' => 'array',
            'channel_ids' => 'array',
            'livemode' => 'boolean',
            'status' => WebhookEndpointStatus::class,
            'consecutive_failures' => 'integer',
            'failing_since' => 'immutable_datetime',
            'warned_at' => 'immutable_datetime',
            'last_success_at' => 'immutable_datetime',
            'last_failure_at' => 'immutable_datetime',
        ];
    }
}
