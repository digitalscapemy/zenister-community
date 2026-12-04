<?php

namespace App\Api\Middleware;

use App\Api\ApiContext;
use App\Api\ApiScope;
use App\Api\Problems\Problem;
use App\Enums\TeamPermission;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The two ceilings of an API key, checked for every endpoint:
 *
 *   1. the scope the endpoint asks for must be on the key
 *      (else `403 insufficient_scope`);
 *   2. the member who created the key must still be in the workspace and
 *      their role must allow the endpoint's permission
 *      (else `403 role_forbidden`).
 *
 * Finer rules ("a contributor may save a draft but not schedule it") are
 * decided by the actions, exactly as in the app.
 *
 *     ->middleware(RequireScope::using(ApiScope::PostsRead, TeamPermission::ViewPosts))
 */
class RequireScope
{
    public static function using(ApiScope $scope, ?TeamPermission $permission = null): string
    {
        return self::class.':'.$scope->value.($permission === null ? '' : ','.$permission->value);
    }

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $scope, ?string $permission = null): Response
    {
        $context = ApiContext::from($request);

        if (! $context->key->hasScope(ApiScope::from($scope))) {
            throw Problem::insufficientScope($scope);
        }

        if ($context->role === null) {
            throw Problem::roleForbidden(detail: 'The member who created this key is no longer in the workspace. Create a new key.');
        }

        $permission = $permission === null ? null : TeamPermission::from($permission);

        if ($permission !== null && ! $context->allows($permission)) {
            throw Problem::roleForbidden($permission);
        }

        return $next($request);
    }
}
