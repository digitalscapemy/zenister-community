<?php

namespace App\Models;

use App\Enums\TeamRole;
use Database\Factories\TeamInvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * An invitation to join a workspace, addressed to an email address.
 *
 * The link in the invitation email carries a random token. Only its SHA-256
 * is stored (`code`), so reading the table does not hand out working links.
 * The token itself exists once, on the model that was just created
 * (`$plainCode`). Inside the app an invitation is addressed by its id:
 * what lets somebody answer it is being signed in with the verified
 * address it was sent to, never knowing the token.
 *
 * @property int $id
 * @property string $code SHA-256 of the emailed token
 * @property int $team_id
 * @property string $email
 * @property TeamRole $role
 * @property int $invited_by
 * @property Carbon|null $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 * @property-read User $inviter
 */
#[Fillable(['team_id', 'email', 'role', 'invited_by', 'expires_at', 'accepted_at'])]
class TeamInvitation extends Model
{
    /** @use HasFactory<TeamInvitationFactory> */
    use HasFactory;

    /**
     * The emailed token, on the instance that was just created only.
     */
    public ?string $plainCode = null;

    /**
     * Bootstrap the model and its traits.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (TeamInvitation $invitation) {
            $invitation->plainCode = empty($invitation->code) ? Str::random(64) : (string) $invitation->code;
            $invitation->code = self::hashCode($invitation->plainCode);
        });
    }

    /**
     * Get the team that the invitation belongs to.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Get the user who sent the invitation.
     *
     * @return BelongsTo<User, $this>
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /**
     * Determine if the invitation has been accepted.
     */
    public function isAccepted(): bool
    {
        return $this->accepted_at !== null;
    }

    /**
     * Determine if the invitation is pending.
     */
    public function isPending(): bool
    {
        return $this->accepted_at === null && ! $this->isExpired();
    }

    /**
     * Determine if the invitation has expired.
     */
    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => TeamRole::class,
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    /**
     * What is stored for an emailed token.
     */
    public static function hashCode(string $code): string
    {
        return hash('sha256', $code);
    }

    /**
     * The invitation an emailed token belongs to, if any.
     */
    public static function findByCode(?string $code): ?self
    {
        if ($code === null || $code === '' || strlen($code) > 128) {
            return null;
        }

        return self::query()->where('code', self::hashCode($code))->first();
    }

    /**
     * A copy for the invitation email, with the emailed token where the
     * notification reads `code`. In memory only: it is never saved.
     */
    public function forMailing(string $plainCode): self
    {
        $copy = clone $this;
        $copy->plainCode = $plainCode;
        $copy->setRawAttributes([...$this->getAttributes(), 'code' => $plainCode], sync: true);

        return $copy;
    }
}
