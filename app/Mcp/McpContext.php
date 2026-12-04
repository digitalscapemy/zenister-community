<?php

namespace App\Mcp;

use App\Enums\TeamPermission;
use App\Mcp\Support\ToolError;
use App\Models\Team;
use App\Models\User;
use App\Posts\PostAccess;

/**
 * Who an MCP request acts as: one member, in the one workspace their token
 * is bound to, with the scopes they granted. Bound for the length of the
 * request by AuthenticateMcp; tools get it from `McpContext::current()`.
 *
 * A tool may do something when the token carries the scope AND the member's
 * role allows it. The role is read from the database on every call, so a
 * change of role, or leaving the workspace, counts at once.
 */
final readonly class McpContext
{
    /**
     * @param  list<string>  $scopes
     */
    public function __construct(
        public User $user,
        public Team $team,
        public array $scopes,
        public ?string $clientId = null,
        public ?string $clientName = null,
    ) {}

    /**
     * @throws ToolError when the request is not an authenticated MCP request
     */
    public static function current(): self
    {
        if (! app()->bound(self::class)) {
            throw new ToolError('unauthenticated', 'Sign in to Zenister to use this tool.', 401);
        }

        return app(self::class);
    }

    public function can(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    /**
     * @throws ToolError insufficient_scope
     */
    public function requireScope(string $scope): void
    {
        if (! $this->can($scope)) {
            throw new ToolError(
                'insufficient_scope',
                "This connection was not given \"{$scope}\". Ask the user to connect Zenister again and allow it.",
                403,
                ['required_scope' => $scope],
            );
        }
    }

    public function access(): PostAccess
    {
        return PostAccess::for($this->user, $this->team);
    }

    public function allows(TeamPermission $permission): bool
    {
        return $this->access()->has($permission);
    }

    /**
     * @throws ToolError role_forbidden
     */
    public function requirePermission(TeamPermission $permission, string $what): void
    {
        if (! $this->allows($permission)) {
            throw new ToolError(
                'role_forbidden',
                "The user's role in {$this->team->name} does not allow them to {$what}.",
                403,
                ['role' => $this->user->teamRole($this->team)?->value],
            );
        }
    }
}
