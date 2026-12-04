<?php

namespace App\Api\Middleware;

use App\Api\ApiContext;
use App\Api\ApiTime;
use App\Api\Problems\Problem;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Models\ApiKey;
use App\Models\Team;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * `Authorization: Bearer zen_live_…` (docs/API.md section 1.2).
 *
 * The key names the workspace: there is no workspace in the path. The
 * request then runs as the member who created the key, so the same actions
 * and the same permission checks as the app apply, and the key can never
 * do more than that member's role (App\Api\Middleware\RequireScope).
 *
 * Only API keys are recognised here. The OAuth access tokens of MCP
 * clients (docs/API.md section 6) are a credential of `/mcp` alone
 * (App\Mcp\Http\AuthenticateMcp): sent to the REST API they are refused
 * like any other value that is not a key (`401 invalid_credentials`).
 */
class AuthenticateApiKey
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->bearer($request);

        if (preg_match(ApiKey::PATTERN, $token) !== 1) {
            throw $this->invalid();
        }

        $key = ApiKey::query()->where('token_hash', ApiKey::hash($token))->first();

        if ($key === null || $key->isRevoked()) {
            throw $this->invalid();
        }

        if ($key->isExpired()) {
            throw new Problem('credentials_expired', Response::HTTP_UNAUTHORIZED, 'This API key has expired. Create a new one.', [
                'expired_at' => ApiTime::format($key->expires_at),
            ], ['WWW-Authenticate' => 'Bearer']);
        }

        $team = Team::query()->find($key->team_id);
        $actor = $key->created_by === null ? null : User::query()->find($key->created_by);

        // The workspace was deleted, or the member the key acts as is gone or suspended.
        if ($team === null || $actor === null || $actor->isSuspended()) {
            throw $this->invalid();
        }

        $this->entitlements->for($team)->ensureFeature(Feature::Api);

        // The key's workspace is the current one for this request only: nothing is saved.
        $actor->setRelation('currentTeam', $team);
        Auth::setUser($actor);

        (new ApiContext($key, $team, $actor, $actor->teamRole($team)))->bind($request);

        $this->touch($key, $request);

        return $next($request);
    }

    private function bearer(Request $request): string
    {
        $header = trim((string) $request->header('Authorization'));

        if ($header === '') {
            throw new Problem('missing_credentials', Response::HTTP_UNAUTHORIZED, 'Send an API key in the Authorization header: "Authorization: Bearer zen_live_…".', [], ['WWW-Authenticate' => 'Bearer']);
        }

        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $match) !== 1) {
            throw $this->invalid();
        }

        return $match[1];
    }

    private function invalid(): Problem
    {
        return new Problem('invalid_credentials', Response::HTTP_UNAUTHORIZED, 'This API key is not valid. It may have been revoked.', [], ['WWW-Authenticate' => 'Bearer']);
    }

    /**
     * Remember when the key was last used, without a write on every request.
     */
    private function touch(ApiKey $key, Request $request): void
    {
        $interval = (int) config('api.last_used_interval');

        if ($key->last_used_at !== null && $key->last_used_at->diffInSeconds(now(), true) < $interval) {
            return;
        }

        ApiKey::query()->whereKey($key->id)->toBase()->update([
            'last_used_at' => now(),
            'last_used_ip' => $request->ip(),
        ]);
    }
}
