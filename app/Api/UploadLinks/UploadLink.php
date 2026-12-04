<?php

namespace App\Api\UploadLinks;

use App\Models\ApiKey;
use App\Models\Media;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A hosted media upload link (docs/API.md E15, E16): a page a person opens
 * without signing in, where they drop files that land in a workspace's
 * media library. Made and used through App\Api\UploadLinks\UploadLinks.
 *
 * The token in the link is never stored: only its SHA-256 (`token_hash`).
 * A link is used up (`completed_at`) when the person says they are done or
 * its last file arrived, and stops working at `expires_at` either way.
 *
 * @property string $id
 * @property int $team_id
 * @property int|null $created_by
 * @property string|null $api_key_id
 * @property string $created_via
 * @property string|null $client_name
 * @property bool $livemode
 * @property string $token_hash
 * @property int $max_files
 * @property int $max_total_bytes
 * @property Carbon $expires_at
 * @property Carbon|null $opened_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 * @property-read User|null $creator
 * @property-read ApiKey|null $key
 */
#[Fillable(['team_id', 'created_by', 'api_key_id', 'created_via', 'client_name', 'livemode', 'token_hash', 'max_files', 'max_total_bytes', 'expires_at', 'opened_at', 'completed_at'])]
#[Hidden(['token_hash'])]
class UploadLink extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const COMPLETED = 'completed';

    public const EXPIRED = 'expired';

    public const VIA_API = 'api';

    public const VIA_MCP = 'mcp';

    protected $table = 'media_upload_links';

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * The member the files are uploaded as.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The API key that made the link; null for a link made through MCP.
     *
     * @return BelongsTo<ApiKey, $this>
     */
    public function key(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class, 'api_key_id');
    }

    /**
     * The files that came in through the link and are still in the library.
     *
     * @return BelongsToMany<Media, $this>
     */
    public function media(): BelongsToMany
    {
        return $this->belongsToMany(Media::class, 'media_upload_link_files', 'upload_link_id', 'media_id')
            ->whereNull('media.deleted_at')
            ->orderBy('media.created_at')
            ->orderBy('media.id');
    }

    public function status(): string
    {
        return match (true) {
            $this->completed_at !== null => self::COMPLETED,
            $this->expires_at->isPast() => self::EXPIRED,
            default => self::PENDING,
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'livemode' => 'boolean',
            'max_files' => 'integer',
            'max_total_bytes' => 'integer',
            'expires_at' => 'datetime',
            'opened_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
