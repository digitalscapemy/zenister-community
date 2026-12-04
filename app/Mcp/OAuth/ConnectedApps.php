<?php

namespace App\Mcp\OAuth;

use App\Audit\Audit;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;

/**
 * The apps (MCP clients) a person has connected, and taking that back.
 *
 * A connection is one app in one workspace. It is alive while the person
 * holds a token for it that is not revoked and can still be used or
 * renewed. Revoking marks every such token and its refresh token revoked,
 * which the very next request of the app runs into.
 */
class ConnectedApps
{
    /**
     * @return list<array{client_id: string, app: string, workspace: array{id: int, name: string}|null, scopes: list<array{id: string, label: string}>, connected_at: string|null, last_renewed_at: string|null}>
     */
    public function for(User $user): array
    {
        // Admin server connections are listed in /admin (App\Mcp\Admin\AdminConnections), not here.
        $tokens = $this->liveTokens($user)->get()
            ->reject(fn (Token $token) => in_array(Scopes::ADMIN, (array) $token->scopes, true))
            ->values();

        if ($tokens->isEmpty()) {
            return [];
        }

        $teams = $user->teams()->get()->keyBy('id');
        $labels = Scopes::grantable();
        $connections = [];

        foreach ($tokens->groupBy(fn (Token $token) => $token->client_id.'|'.Scopes::workspaceId((array) $token->scopes)) as $group) {
            /** @var Token $newest */
            $newest = $group->sortByDesc('created_at')->first();
            $teamId = Scopes::workspaceId((array) $newest->scopes);
            $team = $teamId === null ? null : $teams->get($teamId);

            $connections[] = [
                'client_id' => (string) $newest->client_id,
                'app' => (string) ($newest->client->name ?? 'Unknown app'),
                // Null when the person has left the workspace: the connection no longer works.
                'workspace' => $team instanceof Team ? ['id' => $team->id, 'name' => $team->name] : null,
                'scopes' => array_map(
                    fn (string $id) => ['id' => $id, 'label' => $labels[$id]['label']],
                    Scopes::onlyGrantable((array) $newest->scopes),
                ),
                'connected_at' => self::iso($group->min('created_at')),
                'last_renewed_at' => self::iso($newest->created_at),
            ];
        }

        usort($connections, fn (array $a, array $b) => [$a['app'], $a['workspace']['name'] ?? ''] <=> [$b['app'], $b['workspace']['name'] ?? '']);

        return $connections;
    }

    /**
     * Take an app's access away: everywhere, or in one workspace.
     *
     * @return int How many tokens were revoked.
     */
    public function revoke(User $user, string $clientId, ?int $teamId = null): int
    {
        $tokens = Passport::token()->newQuery()
            ->where('user_id', $user->id)
            ->where('client_id', $clientId)
            ->where('revoked', false)
            ->with('client')
            ->get()
            ->filter(fn (Token $token) => $teamId === null || Scopes::workspaceId((array) $token->scopes) === $teamId)
            ->values();

        if ($tokens->isEmpty()) {
            return 0;
        }

        $ids = $tokens->map(fn (Token $token) => (string) $token->getKey())->all();

        Passport::refreshToken()->newQuery()->whereIn('access_token_id', $ids)->update(['revoked' => true]);
        Passport::token()->newQuery()->whereIn('id', $ids)->update(['revoked' => true]);

        $teams = $user->teams()->get()->keyBy('id');

        foreach ($tokens->groupBy(fn (Token $token) => (int) Scopes::workspaceId((array) $token->scopes)) as $workspaceId => $group) {
            $team = $teams->get($workspaceId);

            Audit::record('mcp.app.revoked', ['oauth_client', $clientId], [
                'app' => $group->first()?->client?->name,
            ], $team instanceof Team ? $team : null, actor: $user);
        }

        return count($ids);
    }

    /**
     * Tokens that still give an app access: not revoked, and either not
     * expired or with a refresh token that can still renew them.
     *
     * @return Builder<Token>
     */
    private function liveTokens(User $user)
    {
        $now = Carbon::now();

        return Passport::token()->newQuery()
            ->where('user_id', $user->id)
            ->where('revoked', false)
            ->where(fn ($query) => $query
                ->where('expires_at', '>', $now)
                ->orWhereHas('refreshToken', fn ($refresh) => $refresh->where('revoked', false)->where('expires_at', '>', $now)))
            ->with('client')
            ->orderBy('created_at');
    }

    private static function iso(mixed $time): ?string
    {
        return $time === null ? null : Carbon::parse($time)->toIso8601String();
    }
}
