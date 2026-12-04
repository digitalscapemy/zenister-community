<?php

namespace App\Mcp\Admin;

use App\Audit\Audit;
use App\Mcp\OAuth\Scopes;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;

/**
 * The apps a superadmin connected to the admin MCP server, and taking that
 * back. A connection is alive while a token with `admin:use` for it is not
 * revoked and can still be used or renewed.
 */
class AdminConnections
{
    /**
     * @return list<array{client_id: string, app: string, connected_at: string|null, last_renewed_at: string|null}>
     */
    public function for(User $user): array
    {
        $now = Carbon::now();

        $tokens = Passport::token()->newQuery()
            ->where('user_id', $user->id)
            ->where('revoked', false)
            ->where(fn ($query) => $query
                ->where('expires_at', '>', $now)
                ->orWhereHas('refreshToken', fn ($refresh) => $refresh->where('revoked', false)->where('expires_at', '>', $now)))
            ->with('client')
            ->orderBy('created_at')
            ->get()
            ->filter(fn (Token $token) => in_array(Scopes::ADMIN, (array) $token->scopes, true));

        $connections = [];

        foreach ($tokens->groupBy('client_id') as $clientId => $group) {
            /** @var Token $newest */
            $newest = $group->sortByDesc('created_at')->first();

            $connections[] = [
                'client_id' => (string) $clientId,
                'app' => (string) ($newest->client->name ?? 'Unknown app'),
                'connected_at' => self::iso($group->min('created_at')),
                'last_renewed_at' => self::iso($newest->created_at),
            ];
        }

        usort($connections, fn (array $a, array $b) => $a['app'] <=> $b['app']);

        return $connections;
    }

    /**
     * Revoke every admin token (and its refresh token) the person holds for an app.
     *
     * @return int How many tokens were revoked.
     */
    public function revoke(User $user, string $clientId): int
    {
        $tokens = Passport::token()->newQuery()
            ->where('user_id', $user->id)
            ->where('client_id', $clientId)
            ->where('revoked', false)
            ->with('client')
            ->get()
            ->filter(fn (Token $token) => in_array(Scopes::ADMIN, (array) $token->scopes, true))
            ->values();

        if ($tokens->isEmpty()) {
            return 0;
        }

        $ids = $tokens->map(fn (Token $token) => (string) $token->getKey())->all();

        Passport::refreshToken()->newQuery()->whereIn('access_token_id', $ids)->update(['revoked' => true]);
        Passport::token()->newQuery()->whereIn('id', $ids)->update(['revoked' => true]);

        Audit::admin('mcp.admin_app.revoked', ['oauth_client', $clientId], [
            'app' => $tokens->first()->client?->name,
        ], summary: $tokens->first()->client?->name, by: $user);

        return count($ids);
    }

    private static function iso(mixed $time): ?string
    {
        return $time === null ? null : Carbon::parse($time)->toIso8601String();
    }
}
