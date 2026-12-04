<?php

namespace Tests\Feature\Api\Support;

use App\Api\ApiScope;
use App\Api\PublicId;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Models\ApiKey;
use App\Models\Team;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Posts\Support\BuildsPosts;

/**
 * Shared setup for the public API tests: a workspace whose plan includes
 * the API, keys of any mode, scope and member, and short ways to call
 * `/api/v1` with one.
 */
trait UsesApi
{
    use BuildsPosts;

    /**
     * A member and their workspace, on a plan that includes the API.
     *
     * @return array{0: User, 1: Team}
     */
    public function apiWorkspace(TeamRole $role = TeamRole::Owner): array
    {
        [$user, $team] = $this->workspace($role);

        $this->allowApi($team);

        return [$user, $team];
    }

    /**
     * Give a workspace API access, as a superadmin's override does.
     *
     * @param  int|null  $calls  Calls per month; null = no limit.
     */
    public function allowApi(Team $team, ?int $calls = null, bool $enabled = true): void
    {
        $team->forceFill(['limit_overrides' => [
            ...($team->limit_overrides ?? []),
            Feature::Api->value => ['value' => $enabled],
            Limit::ApiCallsMonthly->value => ['value' => $calls],
            Limit::PostsMonthly->value => ['value' => 1000],
        ]])->save();

        app(Entitlements::class)->flush();
    }

    /**
     * A key that acts as `$user` in `$team`. Written straight to the
     * table, so a key can exist for any role; the settings screen's own
     * rules are tested through the screen.
     *
     * @param  list<ApiScope>|null  $scopes  Default: everything a key can have.
     * @return string The key itself.
     */
    public function apiKey(User $user, Team $team, ?array $scopes = null, bool $live = true, ?DateTimeInterface $expiresAt = null, string $name = 'Test key'): string
    {
        $token = ($live ? ApiKey::LIVE_PREFIX : ApiKey::TEST_PREFIX).Str::random(40);

        ApiKey::query()->create([
            'team_id' => $team->id,
            'created_by' => $user->id,
            'name' => $name,
            'livemode' => $live,
            'token_prefix' => substr($token, 0, 13),
            'token_last_four' => substr($token, -4),
            'token_hash' => ApiKey::hash($token),
            'scopes' => array_map(fn (ApiScope $scope) => $scope->value, $scopes ?? ApiScope::available()),
            'expires_at' => $expiresAt,
        ]);

        return $token;
    }

    /**
     * Call the API with a key. `$path` is what follows `/api/v1/`.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    public function api(string $token, string $method, string $path, array $data = [], array $headers = []): TestResponse
    {
        return $this->json($method, '/api/v1/'.ltrim($path, '/'), $data, ['Authorization' => "Bearer {$token}", ...$headers]);
    }

    public function chId(string $uuid): string
    {
        return (string) PublicId::encode(PublicId::CHANNEL, $uuid);
    }

    public function postId(string $uuid): string
    {
        return (string) PublicId::encode(PublicId::POST, $uuid);
    }

    public function targetId(string $uuid): string
    {
        return (string) PublicId::encode(PublicId::POST_TARGET, $uuid);
    }

    public function mediaId(string $uuid): string
    {
        return (string) PublicId::encode(PublicId::MEDIA, $uuid);
    }

    /**
     * The record ID behind a public ID the API answered with.
     */
    public function uuid(string $prefix, ?string $publicId): string
    {
        return (string) PublicId::uuid($prefix, $publicId);
    }
}
