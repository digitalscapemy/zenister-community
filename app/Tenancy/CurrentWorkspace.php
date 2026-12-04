<?php

namespace App\Tenancy;

use Closure;

/**
 * The workspace the current HTTP request is allowed to touch.
 *
 * Set by the three doors (EnsureTeamMembership for the app, and
 * ScopeRequestToWorkspace for the public API and MCP) for the length of
 * one request, and cleared when the request is over. While it is set,
 * every query on a workspace-owned model is confined to that workspace
 * (App\Tenancy\WorkspaceScope), whatever the query itself says.
 *
 * Nothing is set in queue workers, the scheduler, /admin or inbound
 * webhooks: that code works across workspaces on purpose and keeps
 * scoping by hand.
 */
final class CurrentWorkspace
{
    private static ?int $teamId = null;

    /** @var list<int|null> */
    private static array $suspended = [];

    public static function id(): ?int
    {
        return self::$teamId;
    }

    public static function set(?int $teamId): void
    {
        self::$teamId = $teamId;
    }

    public static function clear(): void
    {
        self::$teamId = null;
        self::$suspended = [];
    }

    /**
     * A queued job starts: it works on the rows it was given, across
     * workspaces if it has to, exactly as it does in a queue worker. Matters
     * when a job runs inside the request that dispatched it (sync queue).
     */
    public static function enterJob(): void
    {
        self::$suspended[] = self::$teamId;
        self::$teamId = null;
    }

    public static function leaveJob(): void
    {
        if (self::$suspended !== []) {
            self::$teamId = array_pop(self::$suspended);
        }
    }

    /**
     * Run something confined to one workspace, then put back what was there.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function run(?int $teamId, Closure $callback): mixed
    {
        $previous = self::$teamId;
        self::$teamId = $teamId;

        try {
            return $callback();
        } finally {
            self::$teamId = $previous;
        }
    }

    /**
     * Run something that reaches across workspaces on purpose (a queued
     * job, a lookup of who else holds the same platform account).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function without(Closure $callback): mixed
    {
        return self::run(null, $callback);
    }
}
