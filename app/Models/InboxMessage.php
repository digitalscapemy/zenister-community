<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Database\Factories\InboxMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One message of a conversation, in or out. A reply written in Zenister is
 * stored first (`delivery_status` pending) and sent by a job.
 *
 * @property string $id
 * @property int $team_id
 * @property string $channel_id
 * @property string $thread_id
 * @property string|null $external_id
 * @property string|null $parent_external_id
 * @property string $direction
 * @property bool $from_self
 * @property array<string, mixed>|null $author
 * @property string $body
 * @property list<array{type: string, url: string, name?: string, preview_url?: string}>|null $attachments
 * @property bool $hidden
 * @property bool $liked
 * @property string|null $delivery_status
 * @property string|null $error_class
 * @property string|null $error_code
 * @property string|null $error_message
 * @property int|null $sent_by
 * @property string|null $sent_via
 * @property string|null $external_url
 * @property array<string, mixed>|null $platform_meta
 * @property Carbon $sent_at
 * @property Carbon|null $removed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read InboxThread $thread
 * @property-read Channel $channel
 * @property-read User|null $sender
 */
#[Fillable([
    'team_id',
    'channel_id',
    'thread_id',
    'external_id',
    'parent_external_id',
    'direction',
    'from_self',
    'author',
    'body',
    'attachments',
    'hidden',
    'liked',
    'delivery_status',
    'error_class',
    'error_code',
    'error_message',
    'sent_by',
    'sent_via',
    'external_url',
    'platform_meta',
    'sent_at',
    'removed_at',
])]
class InboxMessage extends Model
{
    use BelongsToWorkspace;

    /** @use HasFactory<InboxMessageFactory> */
    use HasFactory, HasUuids;

    public const IN = 'in';

    public const OUT = 'out';

    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'direction' => self::IN,
        'from_self' => false,
        'hidden' => false,
        'liked' => false,
    ];

    /**
     * @return BelongsTo<InboxThread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(InboxThread::class, 'thread_id');
    }

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /**
     * The member who wrote the reply in Zenister.
     *
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function isInbound(): bool
    {
        return $this->direction === self::IN;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_self' => 'boolean',
            'author' => 'array',
            'attachments' => 'array',
            'hidden' => 'boolean',
            'liked' => 'boolean',
            'platform_meta' => 'array',
            'sent_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }
}
