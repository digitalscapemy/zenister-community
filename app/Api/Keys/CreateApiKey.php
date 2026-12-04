<?php

namespace App\Api\Keys;

use App\Api\ApiScope;
use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\TeamPermission;
use App\Exceptions\FeatureNotInPlan;
use App\Models\ApiKey;
use App\Models\Team;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Create an API key for a workspace. The key acts as the member who
 * creates it and never does more than that member's role allows.
 *
 * Returns the row and the key itself. This is the only moment the key
 * exists outside the caller's hands: the database keeps its hash.
 */
class CreateApiKey
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * @param  list<ApiScope>  $scopes
     * @return array{0: ApiKey, 1: string} The stored key and its secret, shown once.
     *
     * @throws AuthorizationException|FeatureNotInPlan|ValidationException
     */
    public function handle(User $actor, Team $team, string $name, array $scopes, bool $livemode = true, ?DateTimeInterface $expiresAt = null): array
    {
        if (! $actor->hasTeamPermission($team, TeamPermission::ManageApiKeys)) {
            throw new AuthorizationException('You are not allowed to manage API keys in this workspace.');
        }

        $this->entitlements->for($team)->ensureFeature(Feature::Api);

        $scopes = array_values(array_unique(array_map(fn (ApiScope $scope) => $scope->value, array_filter($scopes, fn (ApiScope $scope) => $scope->isAvailable()))));

        if ($scopes === []) {
            throw ValidationException::withMessages(['scopes' => 'Pick at least one thing this key may do.']);
        }

        if (ApiKey::query()->where('team_id', $team->id)->active()->count() >= (int) config('api.max_keys')) {
            throw ValidationException::withMessages(['name' => 'This workspace has reached the most API keys it can have. Revoke one you no longer use.']);
        }

        $token = ($livemode ? ApiKey::LIVE_PREFIX : ApiKey::TEST_PREFIX).Str::random(40);

        return DB::transaction(function () use ($actor, $team, $name, $scopes, $livemode, $expiresAt, $token) {
            $key = ApiKey::query()->create([
                'team_id' => $team->id,
                'created_by' => $actor->id,
                'name' => trim($name),
                'livemode' => $livemode,
                'token_prefix' => substr($token, 0, 13),
                'token_last_four' => substr($token, -4),
                'token_hash' => ApiKey::hash($token),
                'scopes' => $scopes,
                'expires_at' => $expiresAt,
            ]);

            Audit::record('api_key.created', $key, [
                'mode' => $livemode ? 'live' : 'test',
                'scopes' => $scopes,
                'expires_at' => $expiresAt?->format(DATE_ATOM),
            ], $team, $key->name, $actor);

            return [$key, $token];
        });
    }
}
