<?php

namespace App\Models;

use App\Enums\PostStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Database\Factories\PostFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One piece of content. It has a target (PostTarget) for every channel it
 * goes to; the targets are what gets scheduled and published.
 *
 * `status` is derived from the targets and written by SettlePost only.
 * Always look a post up inside a workspace (`where('team_id', ...)`).
 *
 * @property string $id
 * @property int $team_id
 * @property int|null $author_id
 * @property string $origin
 * @property PostStatus $status
 * @property string|null $body
 * @property array<string, mixed>|null $options
 * @property array<string, mixed>|null $metadata
 * @property string $schedule_mode
 * @property CarbonImmutable|null $scheduled_at
 * @property string|null $timezone
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $sort_at
 * @property int $revision
 * @property string|null $series_id
 * @property CarbonImmutable|null $occurrence_at
 * @property bool $series_detached
 * @property string|null $batch_import_id
 * @property bool $livemode False = made with a test API key: publishing is simulated, and only test keys see it.
 * @property string|null $api_key_id The API key that made the post, when one did.
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Team $team
 * @property-read User|null $author
 * @property-read Collection<int, PostTarget> $targets
 * @property-read Collection<int, PostMedia> $media
 * @property-read PostSeries|null $series
 */
#[Fillable([
    'team_id',
    'author_id',
    'origin',
    'body',
    'options',
    'metadata',
    'schedule_mode',
    'scheduled_at',
    'timezone',
    'published_at',
    'revision',
])]
class Post extends Model
{
    use BelongsToWorkspace;

    /** @use HasFactory<PostFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    /** Most follow-up parts a thread may have. */
    public const MAX_CHAIN_PARTS = 24;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'origin' => 'web',
        'status' => PostStatus::Draft->value,
        'schedule_mode' => 'draft',
        'revision' => 0,
        'livemode' => true,
    ];

    /**
     * Bootstrap the model and its traits.
     */
    protected static function booted(): void
    {
        // What Plan sorts by: the planned time, else when it went out, else when it was written.
        static::saving(function (Post $post) {
            $post->sort_at = $post->scheduled_at ?? $post->published_at ?? $post->created_at ?? now();
        });
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * @return HasMany<PostTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(PostTarget::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Every media row of the post: its own, its thread parts' and the
     * per channel overrides.
     *
     * @return HasMany<PostMedia, $this>
     */
    public function media(): HasMany
    {
        return $this->hasMany(PostMedia::class)->orderBy('part')->orderBy('position');
    }

    /**
     * The repeating post this one is an occurrence of, if any.
     *
     * @return BelongsTo<PostSeries, $this>
     */
    public function series(): BelongsTo
    {
        return $this->belongsTo(PostSeries::class, 'series_id');
    }

    /**
     * The follow-up parts of a thread, in order. Each is `['text' => string]`;
     * a part's media are the post's media rows with that `part` number
     * (1 for the first follow-up).
     *
     * @return list<array{text: string}>
     */
    public function chain(): array
    {
        $chain = [];

        foreach ((array) ($this->options['chain'] ?? []) as $part) {
            $chain[] = ['text' => (string) ($part['text'] ?? '')];
        }

        return $chain;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PostStatus::class,
            'options' => 'array',
            'metadata' => 'array',
            'scheduled_at' => 'datetime',
            'published_at' => 'datetime',
            'sort_at' => 'datetime',
            'revision' => 'integer',
            'occurrence_at' => 'datetime',
            'series_detached' => 'boolean',
            'livemode' => 'boolean',
        ];
    }
}
