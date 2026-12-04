<?php

namespace App\Models;

use App\Concerns\HasTeams;
use App\Enums\AdminRole;
use App\Enums\UserStatus;
use App\Support\AdminTwoFactor;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property int|null $current_team_id
 * @property AdminRole|null $admin_role
 * @property UserStatus $status
 * @property string|null $status_reason
 * @property int $session_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team|null $currentTeam
 * @property-read Collection<int, Team> $ownedTeams
 * @property-read Collection<int, Membership> $teamMemberships
 * @property-read Collection<int, Team> $teams
 */
#[Fillable(['name', 'email', 'password', 'current_team_id'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'session_version'])]
class User extends Authenticatable implements FilamentUser, MustVerifyEmail, OAuthenticatable, PasskeyUser
{
    // HasApiTokens: OAuth access tokens for connected apps (MCP clients). Not how people sign in.
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory, HasTeams, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => UserStatus::Active->value,
        'session_version' => 0,
    ];

    /**
     * Only superadmins may open the /admin panel. `admin_role`, `status`
     * and `status_reason` are deliberately not mass assignable.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->canAccessAdmin();
    }

    /**
     * Determine if the user may use /admin right now: a superadmin who is
     * not suspended and has two-factor authentication (or a passkey) on.
     */
    public function canAccessAdmin(): bool
    {
        return $this->isSuperadmin() && ! $this->isSuspended() && ! AdminTwoFactor::blocks($this);
    }

    /**
     * Determine if the user is platform staff with full access.
     */
    public function isSuperadmin(): bool
    {
        return $this->admin_role === AdminRole::Superadmin;
    }

    /**
     * Determine if the account is barred from signing in.
     */
    public function isSuspended(): bool
    {
        return $this->status === UserStatus::Suspended;
    }

    /**
     * Determine if the user can log in with a password. Accounts created
     * with Google or GitHub have none until they set one in settings.
     */
    public function hasPassword(): bool
    {
        return ($this->attributes['password'] ?? null) !== null;
    }

    /**
     * Get the Google/GitHub accounts the user can sign in with.
     *
     * @return HasMany<SocialIdentity, $this>
     */
    public function socialIdentities(): HasMany
    {
        return $this->hasMany(SocialIdentity::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'admin_role' => AdminRole::class,
            'status' => UserStatus::class,
            'session_version' => 'integer',
        ];
    }
}
