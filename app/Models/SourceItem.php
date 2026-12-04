<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An item of a feed that was seen. The row is what makes an item set a
 * flow off once and only once.
 *
 * @property string $id
 * @property int $team_id
 * @property string $source_id
 * @property string $guid_hash
 * @property string|null $url
 * @property string|null $title
 * @property string|null $summary
 * @property string|null $author
 * @property string|null $image_url
 * @property CarbonImmutable|null $published_at
 * @property bool $triggered
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Source $source
 */
#[Fillable(['team_id', 'source_id', 'guid_hash', 'url', 'title', 'summary', 'author', 'image_url', 'published_at', 'triggered'])]
class SourceItem extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    /**
     * @return BelongsTo<Source, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'triggered' => 'boolean',
        ];
    }
}
