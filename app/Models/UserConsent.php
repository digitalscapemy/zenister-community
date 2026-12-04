<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * That a person was shown a legal document and agreed to it: the privacy
 * notice and the terms, at sign-up. Kept for as long as the account exists.
 *
 * @property int $id
 * @property int $user_id
 * @property string $document
 * @property string $version
 * @property string $source
 * @property bool $explicit
 * @property string|null $ip
 * @property string|null $user_agent
 * @property Carbon $accepted_at
 * @property-read User $user
 */
#[Fillable(['user_id', 'document', 'version', 'source', 'explicit', 'ip', 'user_agent', 'accepted_at'])]
class UserConsent extends Model
{
    public const PRIVACY = 'privacy';

    public const TERMS = 'terms';

    /** The documents a new account agrees to. */
    public const AT_SIGN_UP = [self::PRIVACY, self::TERMS];

    public $timestamps = false;

    /**
     * The version of the legal documents that is on the site now.
     */
    public static function currentVersion(): string
    {
        return (string) config('site.legal.updated');
    }

    /**
     * Record that a new account agreed to the privacy notice and the terms.
     *
     * @param  string  $source  'register', or the sign-in provider
     * @param  bool  $explicit  a ticked checkbox, as opposed to continuing under a notice
     */
    public static function recordSignUp(User $user, string $source, bool $explicit, ?Request $request = null): void
    {
        foreach (self::AT_SIGN_UP as $document) {
            self::query()->firstOrCreate(
                ['user_id' => $user->id, 'document' => $document, 'version' => self::currentVersion()],
                [
                    'source' => $source,
                    'explicit' => $explicit,
                    'ip' => $request?->ip(),
                    'user_agent' => $request === null ? null : Str::limit((string) $request->userAgent(), 500, ''),
                    'accepted_at' => now(),
                ],
            );
        }
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'explicit' => 'boolean',
            'accepted_at' => 'datetime',
        ];
    }
}
