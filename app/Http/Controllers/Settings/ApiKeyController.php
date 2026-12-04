<?php

namespace App\Http\Controllers\Settings;

use App\Api\ApiScope;
use App\Api\ApiTime;
use App\Api\Keys\CreateApiKey;
use App\Api\Keys\RevokeApiKey;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings, API keys: the keys of one workspace for the public API
 * (docs/API.md section 1.2). Keys are created and revoked here only, never
 * through the API: a key cannot make a key.
 */
class ApiKeyController extends Controller
{
    /** The flash key the new key travels in, once. */
    public const REVEAL = 'apiKey';

    /** How many revoked keys stay listed. */
    private const REVOKED_SHOWN = 10;

    public function index(Team $team, Entitlements $entitlements): Response
    {
        Gate::authorize('workspace', [TeamPermission::ManageApiKeys, $team]);

        $keys = ApiKey::query()->where('team_id', $team->id)->with('creator:id,name')->orderByDesc('created_at')->orderByDesc('id');

        return Inertia::render('settings/api-keys', [
            'workspace' => ['name' => $team->name, 'slug' => $team->slug],
            // False = the plan has no API access: keys cannot be created and existing ones are refused.
            'apiEnabled' => $entitlements->for($team)->allows(Feature::Api),
            'baseUrl' => url('/api/v1'),
            'scopes' => ApiScope::options(),
            'keys' => (clone $keys)->active()->get()->map(fn (ApiKey $key) => $this->present($key))->all(),
            'revokedKeys' => (clone $keys)->whereNotNull('revoked_at')->limit(self::REVOKED_SHOWN)->get()->map(fn (ApiKey $key) => $this->present($key))->all(),
        ]);
    }

    /**
     * Create a key. The key itself is flashed to the next page once; after
     * that only its first and last characters can be seen.
     */
    public function store(Request $request, Team $team, CreateApiKey $action): RedirectResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageApiKeys, $team]);

        $input = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'mode' => ['required', Rule::in(['live', 'test'])],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(array_map(fn (ApiScope $scope) => $scope->value, ApiScope::available()))],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ], [
            'scopes.required' => 'Pick at least one thing this key may do.',
        ]);

        [$key, $token] = $action->handle(
            $request->user(),
            $team,
            $input['name'],
            array_map(fn (string $scope) => ApiScope::from($scope), array_values($input['scopes'])),
            $input['mode'] === 'live',
            isset($input['expires_in_days']) ? now()->addDays((int) $input['expires_in_days']) : null,
        );

        Inertia::flash(self::REVEAL, ['id' => $key->id, 'name' => $key->name, 'token' => $token]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'API key created. Copy it now: it is shown once.']);

        return to_route('api-keys.index', ['team' => $team->slug]);
    }

    /**
     * Revoke a key. It stops working at once.
     */
    public function destroy(Request $request, Team $team, RevokeApiKey $action): RedirectResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageApiKeys, $team]);

        $key = $this->key($request, $team);

        $action->handle($request->user(), $key);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$key->name} was revoked."]);

        return to_route('api-keys.index', ['team' => $team->slug]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ApiKey $key): array
    {
        return [
            'id' => $key->id,
            'name' => $key->name,
            'mode' => $key->livemode ? 'live' : 'test',
            'masked' => $key->masked(),
            'scopes' => $key->scopes,
            'created_by' => $key->creator?->name,
            'created_at' => ApiTime::format($key->created_at),
            'last_used_at' => ApiTime::format($key->last_used_at),
            'expires_at' => ApiTime::format($key->expires_at),
            'expired' => $key->isExpired(),
            'revoked_at' => ApiTime::format($key->revoked_at),
        ];
    }

    /**
     * The key in the URL, looked up inside the workspace in the URL. Never
     * by route model binding, so no lookup can skip the workspace.
     */
    private function key(Request $request, Team $team): ApiKey
    {
        $id = $request->route('apiKey');

        abort_unless(is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return ApiKey::query()->where('team_id', $team->id)->findOrFail($id);
    }
}
