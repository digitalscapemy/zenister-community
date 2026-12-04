<?php

namespace App\Api\Keys;

use App\Audit\Audit;
use App\Enums\TeamPermission;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Revoke an API key. It stops working at once and cannot be brought back;
 * the row stays so the audit log and old posts can still name it.
 */
class RevokeApiKey
{
    /**
     * @throws AuthorizationException
     */
    public function handle(User $actor, ApiKey $key): ApiKey
    {
        $team = $key->team;

        if (! $actor->hasTeamPermission($team, TeamPermission::ManageApiKeys)) {
            throw new AuthorizationException('You are not allowed to manage API keys in this workspace.');
        }

        if ($key->isRevoked()) {
            return $key;
        }

        $key->forceFill(['revoked_at' => now(), 'revoked_by' => $actor->id])->save();

        Audit::record('api_key.revoked', $key, ['mode' => $key->livemode ? 'live' : 'test'], $team, $key->name, $actor);

        return $key;
    }
}
