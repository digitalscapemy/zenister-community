<?php

namespace App\Api;

use App\Api\Problems\Problem;
use App\Enums\TeamPermission;
use App\Enums\TeamRole;
use App\Models\ApiKey;
use App\Models\Team;
use App\Models\User;
use App\Posts\PostAccess;
use Illuminate\Http\Request;
use LogicException;

/**
 * Who an API request is: the key, its workspace, and the member the key
 * acts as (docs/API.md section 1.4: one credential = one workspace).
 *
 * `$role` is that member's role in the workspace today, null when they
 * have left it. The key can do nothing the role cannot.
 */
final readonly class ApiContext
{
    private const ATTRIBUTE = 'api.context';

    public function __construct(
        public ApiKey $key,
        public Team $team,
        public User $actor,
        public ?TeamRole $role,
    ) {}

    public static function from(Request $request): self
    {
        $context = $request->attributes->get(self::ATTRIBUTE);

        if (! $context instanceof self) {
            throw new LogicException('This route is not behind the API key middleware.');
        }

        return $context;
    }

    /**
     * The API request that is being answered right now, or null when the
     * current request is not one (the app, a command, a job).
     */
    public static function current(): ?self
    {
        $context = app()->bound('request') ? request()->attributes->get(self::ATTRIBUTE) : null;

        return $context instanceof self ? $context : null;
    }

    public function bind(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }

    /**
     * False for a `zen_test_` key: publishing is simulated, and only posts
     * made in test mode are visible.
     */
    public function livemode(): bool
    {
        return $this->key->livemode;
    }

    /**
     * Refuse a test key: what is about to change is real and has no test copy.
     *
     * @throws Problem
     */
    public function requireLive(string $what): void
    {
        if (! $this->livemode()) {
            throw Problem::liveKeyRequired("A test key cannot {$what}. Use a live key.");
        }
    }

    public function allows(TeamPermission $permission): bool
    {
        return $this->role?->hasPermission($permission) ?? false;
    }

    public function posts(): PostAccess
    {
        return PostAccess::for($this->actor, $this->team);
    }
}
