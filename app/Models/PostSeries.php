<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Posts\SeriesRule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A repeating post: the rule (daily, weekly, monthly at a wall clock time)
 * and the content its occurrences are written from. Every occurrence is an
 * ordinary Post with `series_id` and `occurrence_at`.
 *
 * Always look a series up inside a workspace (`where('team_id', ...)`).
 *
 * @property string $id
 * @property int $team_id
 * @property array<string, mixed> $template
 * @property string $frequency
 * @property int $interval
 * @property list<int>|null $weekdays
 * @property int|null $month_day
 * @property string $local_time
 * @property string $timezone
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property int|null $max_occurrences
 * @property int $occurrences_created
 * @property CarbonImmutable|null $materialized_until
 * @property string $status
 * @property bool $uses_queue
 * @property int|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Team $team
 * @property-read User|null $creator
 * @property-read Collection<int, Post> $posts
 */
class PostSeries extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    public const ENDED = 'ended';

    protected $table = 'post_series';

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'interval' => 1,
        'occurrences_created' => 0,
        'status' => self::ACTIVE,
        'uses_queue' => false,
    ];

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
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The occurrences, skipped (deleted) ones left out.
     *
     * @return HasMany<Post, $this>
     */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class, 'series_id')->orderBy('occurrence_at');
    }

    /**
     * An occurrence was edited, moved or unscheduled by a person: from now
     * on, changes to the series leave it alone. Does nothing for a post
     * that is not part of a series.
     */
    public static function touchedByHand(Post $post): void
    {
        if ($post->getAttribute('series_id') === null) {
            return;
        }

        Post::query()->whereKey($post->id)->where('series_detached', false)->update(['series_detached' => true]);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    public function rule(): SeriesRule
    {
        return new SeriesRule(
            frequency: $this->frequency,
            interval: $this->interval,
            weekdays: $this->weekdays ?? [],
            monthDay: $this->month_day,
            localTime: $this->local_time,
            timezone: $this->timezone,
            startsOn: $this->starts_on->toDateString(),
            endsOn: $this->ends_on?->toDateString(),
        );
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'template' => 'array',
            'interval' => 'integer',
            'weekdays' => 'array',
            'month_day' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'max_occurrences' => 'integer',
            'occurrences_created' => 'integer',
            'materialized_until' => 'datetime',
            'uses_queue' => 'boolean',
        ];
    }
}
