<?php

namespace App\Mcp\Admin;

use App\Mcp\Support\ToolError;
use App\Models\User;

/**
 * Who a request to the superadmin MCP server (`/mcp/admin`) acts as: one
 * superadmin, through one connected app. Bound for the length of the
 * request by App\Mcp\Admin\Http\AuthenticateAdminMcp; tools get it from
 * `AdminMcpContext::current()`.
 *
 * It is a different class from App\Mcp\McpContext on purpose: code that
 * asks for a workspace context (and the audit log's "connected app"
 * attribution) never finds one here, so entries are written as the admin.
 */
final readonly class AdminMcpContext
{
    /**
     * @param  list<string>  $scopes
     */
    public function __construct(
        public User $user,
        public array $scopes,
        public ?string $clientId = null,
        public ?string $clientName = null,
    ) {}

    /**
     * @throws ToolError when the request is not an authenticated admin MCP request
     */
    public static function current(): self
    {
        if (! app()->bound(self::class)) {
            throw new ToolError('unauthenticated', 'Sign in to Zenister as a superadmin to use this tool.', 401);
        }

        return app(self::class);
    }
}
