<?php

namespace App\Audit;

/**
 * Who an audit entry is attributed to (`audit_logs.actor_type`).
 */
enum AuditActor: string
{
    /** A person using the product. */
    case User = 'user';

    /** A superadmin working in /admin. */
    case Admin = 'admin';

    /** Nobody signed in: an artisan command, a job, a webhook. */
    case System = 'system';

    /** A member's API key (`audit_logs.via_id` is the key, `actor_id` the member it acts as). */
    case ApiKey = 'api_key';

    /** An app a member connected through MCP (`via_id` is the OAuth client, `actor_id` the member). */
    case McpClient = 'mcp_client';

    /** A flow (`via_id` is the flow, `actor_id` the member it acts as). */
    case Flow = 'flow';

    /**
     * Get the display label for the actor type.
     */
    public function label(): string
    {
        return match ($this) {
            self::ApiKey => 'API key',
            self::McpClient => 'Connected app',
            default => ucfirst($this->value),
        };
    }

    /**
     * Whether the entry was made through something a member set up (a key,
     * a connected app, a flow) and not by the member's own hand.
     */
    public function isDelegated(): bool
    {
        return in_array($this, [self::ApiKey, self::McpClient, self::Flow], true);
    }
}
