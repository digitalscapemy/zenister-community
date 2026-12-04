<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An RSS or Atom feed a workspace follows. New items set off the flows
 * that listen to it. See docs/DATA-MODEL.md section 3.8.
 *
 * Always look a source up inside a workspace (`where('team_id', ...)`).
 *
 * @property string $id
 * @property int $team_id
 * @property string $kind
 * @property string $url
 * @property string $url_hash
 * @property string|null $title
 * @property string|null $site_url
 * @property string $status
 * @property string|null $etag
 * @property string|null $last_modified
 * @property CarbonImmutable|null $baselined_at
 * @property int $poll_interval_seconds
 * @property CarbonImmutable|null $next_poll_at
 * @property CarbonImmutable|null $lease_expires_at
 * @property CarbonImmutable|null $last_polled_at
 * @property CarbonImmutable|null $last_item_at
 * @property int $failures
 * @property string|null $last_error
 * @property int|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Team $team
 * @property-read Collection<int, SourceItem> $items
 */
#[Fillable(['team_id', 'kind', 'url', 'url_hash', 'title', 'site_url', 'poll_interval_seconds', 'created_by'])]
class Source extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const ACTIVE = 'active';

    public const FAILING = 'failing';

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'kind' => 'rss',
        'status' => self::ACTIVE,
        'poll_interval_seconds' => 900,
        'failures' => 0,
    ];

    /**
     * What the unique index is on: the address, trimmed.
     */
    public static function hashUrl(string $url): string
    {
        return hash('sha256', trim($url));
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return HasMany<SourceItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SourceItem::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'baselined_at' => 'datetime',
            'next_poll_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'last_polled_at' => 'datetime',
            'last_item_at' => 'datetime',
            'poll_interval_seconds' => 'integer',
            'failures' => 'integer',
        ];
    }
}
