<?php

namespace App\Models;

use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Enums\PublishErrorClass;
use App\Exceptions\Posts\InvalidTransition;
use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Database\Factories\PostTargetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A post for one channel. The row the engine schedules, claims and
 * publishes. See docs/ARCHITECTURE.md sections 5.1 to 5.4.
 *
 * Change `status` only through `transitionTo()` (or the engine's guarded
 * updates), never by assignment.
 *
 * @property string $id
 * @property int $team_id
 * @property string $post_id
 * @property string $channel_id
 * @property string $platform
 * @property string $post_type
 * @property PostTargetStatus $status
 * @property string|null $body_override
 * @property bool $has_media_override
 * @property array<string, mixed>|null $options
 * @property CarbonImmutable|null $scheduled_at
 * @property bool $has_time_override
 * @property CarbonImmutable|null $slot_at
 * @property CarbonImmutable|null $due_at
 * @property HoldReason|null $hold_reason
 * @property CarbonImmutable|null $held_at
 * @property int $attempts
 * @property string|null $lease_token
 * @property CarbonImmutable|null $lease_expires_at
 * @property CarbonImmutable|null $claimed_at
 * @property CarbonImmutable|null $processing_since
 * @property CarbonImmutable|null $published_at
 * @property string|null $external_id
 * @property string|null $external_url
 * @property PublishErrorClass|null $error_class
 * @property string|null $error_code
 * @property string|null $error_message
 * @property array<string, mixed>|null $error_detail
 * @property CarbonImmutable|null $usage_period
 * @property CarbonImmutable|null $notified_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Post $post
 * @property-read Channel $channel
 * @property-read Collection<int, PostMedia> $mediaOverrides
 * @property-read Collection<int, PublishAttempt> $publishAttempts
 * @property-read Collection<int, PublishStep> $steps
 */
#[Fillable([
    'team_id',
    'post_id',
    'channel_id',
    'platform',
    'post_type',
    'body_override',
    'has_media_override',
    'options',
    'scheduled_at',
    'has_time_override',
])]
class PostTarget extends Model
{
    use BelongsToWorkspace;

    /** @use HasFactory<PostTargetFactory> */
    use HasFactory, HasUuids;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'post_type' => 'feed',
        'status' => PostTargetStatus::Draft->value,
        'has_media_override' => false,
        'has_time_override' => false,
        'attempts' => 0,
    ];

    /**
     * @return BelongsTo<Post, $this>
     */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /**
     * This channel's own media, when `has_media_override` is on.
     *
     * @return HasMany<PostMedia, $this>
     */
    public function mediaOverrides(): HasMany
    {
        return $this->hasMany(PostMedia::class)->orderBy('part')->orderBy('position');
    }

    /**
     * @return HasMany<PublishAttempt, $this>
     */
    public function publishAttempts(): HasMany
    {
        return $this->hasMany(PublishAttempt::class)->orderBy('attempt_no');
    }

    /**
     * @return HasMany<PublishStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(PublishStep::class)->orderBy('seq');
    }

    /**
     * Scheduled targets that are waiting for something other than their time.
     *
     * @param  Builder<PostTarget>  $query
     */
    public function scopeHeld(Builder $query): void
    {
        $query->where('status', PostTargetStatus::Scheduled->value)->whereNotNull('hold_reason');
    }

    public function isHeld(): bool
    {
        return $this->status === PostTargetStatus::Scheduled && $this->hold_reason !== null;
    }

    /**
     * Move to another status, with the attributes that belong to the move.
     * The single place a target's status is written outside the engine's
     * guarded bulk updates.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidTransition
     */
    public function transitionTo(PostTargetStatus $to, array $attributes = []): void
    {
        if (! $this->status->canTransitionTo($to)) {
            throw new InvalidTransition($this->status->value, $to->value);
        }

        $this->forceFill([...$attributes, 'status' => $to])->save();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PostTargetStatus::class,
            'has_media_override' => 'boolean',
            'has_time_override' => 'boolean',
            'options' => 'array',
            'scheduled_at' => 'datetime',
            'slot_at' => 'datetime',
            'due_at' => 'datetime',
            'hold_reason' => HoldReason::class,
            'held_at' => 'datetime',
            'attempts' => 'integer',
            'lease_expires_at' => 'datetime',
            'claimed_at' => 'datetime',
            'processing_since' => 'datetime',
            'published_at' => 'datetime',
            'error_class' => PublishErrorClass::class,
            'error_detail' => 'array',
            'usage_period' => 'date',
            'notified_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }
}
