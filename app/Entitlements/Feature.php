<?php

namespace App\Entitlements;

/**
 * On/off plan features. The value is the key stored in `plans.entitlements`
 * and `teams.limit_overrides`.
 *
 * Source of the list: the product spec section 9.
 */
enum Feature: string
{
    case Inbox = 'inbox.access';
    case Insights = 'insights.access';
    case Api = 'api.access';
    case Mcp = 'mcp.access';

    /**
     * The name used in API responses, error payloads and Inertia props.
     */
    public function apiName(): string
    {
        return match ($this) {
            self::Inbox => 'inbox',
            self::Insights => 'insights',
            self::Api => 'api',
            self::Mcp => 'mcp',
        };
    }

    /**
     * Human readable name, used in messages shown to people.
     */
    public function label(): string
    {
        return match ($this) {
            self::Inbox => 'Inbox',
            self::Insights => 'Insights',
            self::Api => 'API access',
            self::Mcp => 'MCP access',
        };
    }
}
