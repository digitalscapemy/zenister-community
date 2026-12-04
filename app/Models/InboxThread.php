<?php

namespace App\Models;

use App\Connectors\Inbox\InboxKind;
use App\Inbox\ThreadStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Database\Factories\InboxThreadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One conversation in the inbox: a comment with its replies, a direct
 * message conversation, a review with its answer, or a mention.
 *
 * @property string $id
 * @property int $team_id
 * @property string $channel_id
 * @property string $platform
 * @property InboxKind $kind
 * @property string $external_thread_id
 * @property string|null $post_target_id
 * @property string|null $external_post_id
 * @property string|null $external_post_url
 * @property string|null $post_excerpt
 * @property array<string, mixed>|null $participant
 * @property string|null $participant_external_id
 * @property string|null $participant_search
 * @property ThreadStatus $status
 * @property Carbon|null $snoozed_until Open, but out of the list until then. A moment in the past means it came back and nobody has opened it since.
 * @property int|null $snoozed_by
 * @property int|null $assignee_id
 * @property int|null $rating
 * @property int $unread_count
 * @property int $message_count
 * @property Carbon $last_message_at
 * @property Carbon|null $last_inbound_at
 * @property string|null $last_message_preview
 * @property Carbon|null $reply_window_ends_at
 * @property string|null $external_url
 * @property array<string, mixed>|null $platform_meta
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 * @property-read Channel $channel
 * @property-read User|null $assignee
 * @property-read PostTarget|null $postTarget
 */
#[Fillable([
    'team_id',
    'channel_id',
    'platform',
    'kind',
    'external_thread_id',
    'post_target_id',
    'external_post_id',
    'external_post_url',
    'post_excerpt',
    'participant',
    'participant_external_id',
    'participant_search',
    'status',
    'assignee_id',
    'rating',
    'unread_count',
    'message_count',
    'last_message_at',
    'last_inbound_at',
    'last_message_preview',
    'reply_window_ends_at',
    'external_url',
    'platform_meta',
])]
class InboxThread extends Model
{
    use BelongsToWorkspace;

    /** @use HasFactory<InboxThreadFactory> */
    use HasFactory, HasUuids;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => ThreadStatus::Open->value,
        'unread_count' => 0,
        'message_count' => 0,
    ];

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /**
     * @return BelongsTo<PostTarget, $this>
     */
    public function postTarget(): BelongsTo
    {
        return $this->belongsTo(PostTarget::class);
    }

    /**
     * @return HasMany<InboxMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(InboxMessage::class, 'thread_id');
    }

    /**
     * @return HasMany<InboxNote, $this>
     */
    public function notes(): HasMany
    {
        return $this->hasMany(InboxNote::class, 'thread_id');
    }

    /**
     * Whether the platform still accepts a reply (Meta closes a direct
     * message conversation 24 hours after the person's last message).
     */
    public function replyWindowOpen(): bool
    {
        return $this->reply_window_ends_at === null || $this->reply_window_ends_at->isFuture();
    }

    /**
     * Out of the Open list until `snoozed_until`.
     */
    public function isSnoozed(): bool
    {
        return $this->status === ThreadStatus::Open && $this->snoozed_until !== null && $this->snoozed_until->isFuture();
    }

    /**
     * Came back from a snooze, and nobody has opened it since.
     */
    public function isBackFromSnooze(): bool
    {
        return $this->status === ThreadStatus::Open && $this->snoozed_until !== null && ! $this->snoozed_until->isFuture();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => InboxKind::class,
            'status' => ThreadStatus::class,
            'snoozed_until' => 'datetime',
            'participant' => 'array',
            'platform_meta' => 'array',
            'rating' => 'integer',
            'unread_count' => 'integer',
            'message_count' => 'integer',
            'last_message_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'reply_window_ends_at' => 'datetime',
        ];
    }
}
