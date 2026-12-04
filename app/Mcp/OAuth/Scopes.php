<?php

namespace App\Mcp\OAuth;

use App\Models\Team;

/**
 * What a connected app (an MCP client) may be allowed to do. The names are
 * the scope vocabulary of docs/API.md section 1.3, limited to what the MCP
 * tools use today. Add a scope here when a tool needs one.
 *
 * Two scopes are not chosen by the person:
 *   mcp:use   every MCP token carries it;
 *   ws:{id}   the one workspace the token is bound to, added at consent.
 *
 * One more is apart from all of them: `admin:use`, the only scope of a
 * token for the superadmin server at `/mcp/admin` (App\Mcp\Admin). It is
 * never offered on the workspace consent screen and never sits on a token
 * together with `mcp:use` or `ws:{id}`, so neither token works on the
 * other server.
 *
 * What a token can really do is its scopes crossed with the member's role
 * in that workspace, read at the moment of each call.
 */
final class Scopes
{
    public const MCP = 'mcp:use';

    /** The superadmin MCP server (`/mcp/admin`). Alone on its token. */
    public const ADMIN = 'admin:use';

    public const WORKSPACE_READ = 'workspace:read';

    public const CHANNELS_READ = 'channels:read';

    public const CHANNELS_WRITE = 'channels:write';

    public const MEDIA_READ = 'media:read';

    public const MEDIA_WRITE = 'media:write';

    public const POSTS_READ = 'posts:read';

    public const POSTS_WRITE = 'posts:write';

    public const INBOX_READ = 'inbox:read';

    public const INBOX_WRITE = 'inbox:write';

    public const INSIGHTS_READ = 'insights:read';

    public const FLOWS_READ = 'flows:read';

    public const FLOWS_WRITE = 'flows:write';

    private const WORKSPACE_PREFIX = 'ws:';

    /**
     * The scopes a person can grant, each with the sentence shown at consent.
     *
     * @return array<string, array{label: string, description: string, write: bool}>
     */
    public static function grantable(): array
    {
        return [
            self::WORKSPACE_READ => ['label' => 'See the workspace', 'description' => 'Name, timezone, plan and how much of it is used.', 'write' => false],
            self::CHANNELS_READ => ['label' => 'See channels', 'description' => 'Connected channels, their health, their limits and their queue slots.', 'write' => false],
            self::CHANNELS_WRITE => ['label' => 'Check channels and set queues', 'description' => 'Ask a platform whether a connection still works, change queue slots, and make links for connecting a channel.', 'write' => true],
            self::MEDIA_READ => ['label' => 'See media', 'description' => 'Files in the media library.', 'write' => false],
            self::MEDIA_WRITE => ['label' => 'Add media', 'description' => 'Import files from a public address into the library, and make links where files are uploaded into it.', 'write' => true],
            self::POSTS_READ => ['label' => 'See posts', 'description' => 'Drafts, scheduled and published posts with their results, and batches.', 'write' => false],
            self::POSTS_WRITE => ['label' => 'Write and publish posts', 'description' => 'Create, edit, schedule, publish, retry and delete posts, one by one or as a batch.', 'write' => true],
            self::INBOX_READ => ['label' => 'Read the inbox', 'description' => 'Comments, messages, reviews and mentions, with the team\'s notes.', 'write' => false],
            self::INBOX_WRITE => ['label' => 'Reply in the inbox', 'description' => 'Answer people on your channels, in your name, and assign, snooze and close conversations.', 'write' => true],
            self::INSIGHTS_READ => ['label' => 'See insights', 'description' => 'How channels and posts performed.', 'write' => false],
            self::FLOWS_READ => ['label' => 'See flows', 'description' => 'Automations and what their runs did.', 'write' => false],
            self::FLOWS_WRITE => ['label' => 'Switch flows', 'description' => 'Switch automations on and off.', 'write' => true],
        ];
    }

    /**
     * Every scope Passport has to know about, with a description.
     *
     * @return array<string, string>
     */
    public static function registered(): array
    {
        $scopes = [self::MCP => 'Use Zenister through an MCP client'];

        foreach (self::grantable() as $id => $scope) {
            $scopes[$id] = $scope['label'];
        }

        return $scopes;
    }

    /**
     * What Passport is told exists: every workspace scope plus the admin one.
     * Not what a workspace client is offered (that is `registered()`).
     *
     * @return array<string, string>
     */
    public static function passport(): array
    {
        return [...self::registered(), self::ADMIN => 'Act as a Zenister superadmin through an MCP client'];
    }

    /**
     * @return list<string>
     */
    public static function grantableIds(): array
    {
        return array_keys(self::grantable());
    }

    /**
     * The scope that binds a token to one workspace.
     *
     * @return non-empty-string
     */
    public static function forWorkspace(Team|int $team): string
    {
        return self::WORKSPACE_PREFIX.($team instanceof Team ? $team->id : $team);
    }

    public static function isWorkspaceScope(string $scope): bool
    {
        return preg_match('/^'.self::WORKSPACE_PREFIX.'[1-9][0-9]*$/', $scope) === 1;
    }

    /**
     * The workspace a list of scopes is bound to. Null when it names none,
     * or more than one: a token acts in exactly one workspace.
     *
     * @param  array<array-key, mixed>  $scopes
     */
    public static function workspaceId(array $scopes): ?int
    {
        $ids = [];

        foreach ($scopes as $scope) {
            if (is_string($scope) && self::isWorkspaceScope($scope)) {
                $ids[] = (int) substr($scope, strlen(self::WORKSPACE_PREFIX));
            }
        }

        $ids = array_values(array_unique($ids));

        return count($ids) === 1 ? $ids[0] : null;
    }

    /**
     * The grantable scopes in a list, in display order.
     *
     * @param  array<array-key, mixed>  $scopes
     * @return list<string>
     */
    public static function onlyGrantable(array $scopes): array
    {
        return array_values(array_filter(self::grantableIds(), fn (string $id) => in_array($id, $scopes, true)));
    }
}
