<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A file derived from a media item: its thumbnail today, posters and
 * per-platform transcodes later. One per media and profile.
 *
 * Its bytes count towards the workspace's storage: saving or deleting one
 * through the model updates `media.variants_bytes`. After a delete that
 * skips the model (`$media->variants()->delete()`), call
 * `Media::recountVariantBytes()`.
 *
 * @property string $id
 * @property string $media_id
 * @property string $profile
 * @property string $status
 * @property string|null $storage_key
 * @property string|null $mime
 * @property int|null $size_bytes
 * @property int|null $width
 * @property int|null $height
 * @property int|null $duration_ms
 * @property string|null $error_code
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Media $media
 */
#[Fillable([
    'media_id',
    'profile',
    'status',
    'storage_key',
    'mime',
    'size_bytes',
    'width',
    'height',
    'duration_ms',
    'error_code',
])]
class MediaVariant extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const READY = 'ready';

    public const FAILED = 'failed';

    protected static function booted(): void
    {
        static::saved(fn (MediaVariant $variant) => Media::recountVariantBytes($variant->media_id));
        static::deleted(fn (MediaVariant $variant) => Media::recountVariantBytes($variant->media_id));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Media, $this>
     */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }
}
