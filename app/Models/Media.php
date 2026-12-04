<?php

namespace App\Models;

use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Media\MediaStorage;
use App\Models\Concerns\BelongsToWorkspace;
use Closure;
use Database\Factories\MediaFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * A file in a workspace's media library. The bytes are on the `media` disk
 * under `storage_key`; nothing here is public. Hand out `temporaryUrl()`,
 * or read with `readStream()`.
 *
 * Always look media up inside a workspace (`Media::forTeam($team)`), never
 * by ID alone.
 *
 * `kind` is a plain string (image, video, gif, document); `kindEnum()` gives
 * the enum. `mime_type` is an alias of the `mime` column.
 *
 * @property string $id
 * @property int $team_id
 * @property int|null $uploaded_by
 * @property string $origin
 * @property string $kind
 * @property MediaStatus $status
 * @property string $storage_key
 * @property string $original_name
 * @property string $mime
 * @property string $mime_type
 * @property int $size_bytes
 * @property int $variants_bytes
 * @property string|null $checksum
 * @property int|null $width
 * @property int|null $height
 * @property int|null $duration_ms
 * @property array<string, mixed>|null $probe
 * @property string|null $alt_text
 * @property string|null $upload_id
 * @property Carbon|null $upload_expires_at
 * @property string|null $error_code
 * @property bool $livemode
 * @property Carbon|null $last_used_at
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 * @property-read User|null $uploader
 * @property-read MediaVariant|null $thumbnail
 */
#[Fillable([
    'team_id',
    'uploaded_by',
    'origin',
    'kind',
    'status',
    'storage_key',
    'original_name',
    'mime',
    'size_bytes',
    'checksum',
    'width',
    'height',
    'duration_ms',
    'probe',
    'alt_text',
    'upload_id',
    'upload_expires_at',
    'error_code',
    'livemode',
    'last_used_at',
    'deleted_at',
])]
class Media extends Model
{
    use BelongsToWorkspace;

    /** @use HasFactory<MediaFactory> */
    use HasFactory, HasUuids;

    /** Variant profile of the small preview image. */
    public const THUMBNAIL = 'thumb';

    /** What a file takes of the plan's storage, in SQL: itself plus its derived files (thumbnail, poster). */
    public const STORAGE_BYTES = 'size_bytes + variants_bytes';

    protected $table = 'media';

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'origin' => 'upload',
        'status' => 'awaiting_upload',
        'livemode' => true,
    ];

    /** @var (Closure(Media): bool)|null */
    private static ?Closure $inUseResolver = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => MediaStatus::class,
            'size_bytes' => 'integer',
            'variants_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'duration_ms' => 'integer',
            'probe' => 'array',
            'livemode' => 'boolean',
            'upload_expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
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
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * @return HasMany<MediaVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(MediaVariant::class);
    }

    /**
     * @return HasOne<MediaVariant, $this>
     */
    public function thumbnail(): HasOne
    {
        return $this->hasOne(MediaVariant::class)
            ->where('profile', self::THUMBNAIL)
            ->where('status', MediaVariant::READY);
    }

    /**
     * Media of one workspace that has not been deleted. The only way media
     * should ever be looked up.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeForTeam(Builder $query, Team|int $team): void
    {
        $query->where('team_id', $team instanceof Team ? $team->id : $team)->whereNull('deleted_at');
    }

    /**
     * Media that is checked and usable in a post.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeReady(Builder $query): void
    {
        $query->where('status', MediaStatus::Ready->value);
    }

    /**
     * What counts towards a workspace's storage: everything that is not
     * deleted or failed. An open upload counts with its declared size, so
     * parallel uploads cannot overshoot the plan together. Sum
     * `Media::STORAGE_BYTES` over it, so thumbnails and posters are counted.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeCountedForStorage(Builder $query): void
    {
        $query->whereNull('deleted_at')->where('status', '!=', MediaStatus::Failed->value);
    }

    /**
     * Alias of the `mime` column: the file's real type, read from its bytes.
     *
     * @return Attribute<string, never>
     */
    protected function mimeType(): Attribute
    {
        return Attribute::get(fn (): string => (string) $this->mime);
    }

    /**
     * Storage keys of the files derived from this one (thumbnail, ...).
     *
     * @return list<string>
     */
    public function variantKeys(): array
    {
        $keys = [];

        foreach ($this->variants as $variant) {
            if ($variant->storage_key !== null) {
                $keys[] = $variant->storage_key;
            }
        }

        return $keys;
    }

    /**
     * Write down what the derived files of a media item add up to. Called
     * whenever one of them is made, changed or removed (MediaVariant), and
     * after they are removed in one go.
     */
    public static function recountVariantBytes(string $mediaId): int
    {
        $bytes = (int) MediaVariant::query()->where('media_id', $mediaId)->sum('size_bytes');

        // Not through the model: `updated_at` says when a person changed the file.
        static::query()->whereKey($mediaId)->toBase()->update(['variants_bytes' => $bytes]);

        return $bytes;
    }

    public function kindEnum(): MediaKind
    {
        return MediaKind::from($this->kind);
    }

    public function isReady(): bool
    {
        return $this->status === MediaStatus::Ready;
    }

    /**
     * A short-lived address the file can be fetched from, by a browser or by
     * a platform that pulls media itself. On R2 it is a presigned address;
     * on the local disk a signed route of this app.
     */
    public function temporaryUrl(?DateTimeInterface $expiresAt = null): string
    {
        return app(MediaStorage::class)->temporaryUrl(
            $this->storage_key,
            $expiresAt ?? now()->addMinutes((int) config('media.url_ttl')),
            $this->mime,
        );
    }

    /**
     * A short-lived address of the thumbnail, or null when there is none
     * (documents, videos on a machine without ffmpeg).
     */
    public function thumbnailUrl(?DateTimeInterface $expiresAt = null): ?string
    {
        $thumbnail = $this->thumbnail;

        if ($thumbnail === null || $thumbnail->storage_key === null) {
            return null;
        }

        return app(MediaStorage::class)->temporaryUrl(
            $thumbnail->storage_key,
            $expiresAt ?? now()->addMinutes((int) config('media.url_ttl')),
            $thumbnail->mime,
        );
    }

    /**
     * The file's bytes as a stream, for connectors that upload to a
     * platform in chunks. The caller closes it.
     *
     * @return resource
     */
    public function readStream()
    {
        $stream = app(MediaStorage::class)->disk()->readStream($this->storage_key);

        if (! is_resource($stream)) {
            throw new RuntimeException("Media [{$this->id}] could not be read from storage.");
        }

        return $stream;
    }

    /**
     * `$length` bytes of the file from `$offset`, for connectors that send a
     * large file to a platform chunk by chunk and may resume in the middle.
     */
    public function readRange(int $offset, int $length): string
    {
        return app(MediaStorage::class)->readRange($this->storage_key, $offset, $length);
    }

    /**
     * Whether something still needs this file, so it must not be deleted:
     * a post that is scheduled or publishing. Answers false until the posts
     * module registers its check with `Media::resolveInUseUsing()`.
     */
    public function isInUse(): bool
    {
        return self::$inUseResolver !== null && (self::$inUseResolver)($this);
    }

    /**
     * Register the check behind `isInUse()`. Pass null to remove it.
     *
     * @param  (Closure(Media): bool)|null  $resolver
     */
    public static function resolveInUseUsing(?Closure $resolver): void
    {
        self::$inUseResolver = $resolver;
    }
}
