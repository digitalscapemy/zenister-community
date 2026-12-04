<?php

namespace App\Models;

use App\Api\ApiScope;
use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A key for the public API (docs/API.md section 1.2). It belongs to one
 * workspace and acts as the member who created it, limited to its scopes.
 *
 * The key itself is never stored: only its SHA-256 (`token_hash`) and
 * enough of its start and end to recognise it in a list. Create one with
 * App\Api\Keys\CreateApiKey, which is also the only place the full key
 * exists.
 *
 * @property string $id
 * @property int $team_id
 * @property int|null $created_by
 * @property string $name
 * @property bool $livemode
 * @property string $token_prefix
 * @property string $token_last_four
 * @property string $token_hash
 * @property list<string> $scopes
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $last_used_at
 * @property string|null $last_used_ip
 * @property CarbonImmutable|null $revoked_at
 * @property int|null $revoked_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Team $team
 * @property-read User|null $creator
 */
#[Fillable(['team_id', 'created_by', 'name', 'livemode', 'token_prefix', 'token_last_four', 'token_hash', 'scopes', 'expires_at'])]
#[Hidden(['token_hash'])]
class ApiKey extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const LIVE_PREFIX = 'zen_live_';

    public const TEST_PREFIX = 'zen_test_';

    /** What a key looks like: the prefix, then 40 letters and digits. */
    public const PATTERN = '/^zen_(live|test)_[A-Za-z0-9]{40}$/';

    /**
     * The value stored for a key: its SHA-256. Keys are long and random, so
     * a plain hash is enough and lets a key be found with one indexed lookup.
     */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * The member the key acts as.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Keys that have not been revoked.
     *
     * @param  Builder<ApiKey>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function hasScope(ApiScope $scope): bool
    {
        return in_array($scope->value, $this->scopes, true);
    }

    /**
     * How the key is shown after the one time it was revealed, e.g.
     * `zen_live_a1b2…9xYz`.
     */
    public function masked(): string
    {
        return "{$this->token_prefix}…{$this->token_last_four}";
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'livemode' => 'boolean',
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
