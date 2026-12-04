<?php

namespace App\Tenancy;

use App\Api\ApiContext;
use App\Mcp\McpContext;
use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds a public API or MCP request to the workspace of its credential
 * (App\Tenancy\CurrentWorkspace). Goes right after the middleware that
 * authenticates: `ScopeRequestToWorkspace::class.':api'` or `':mcp'`.
 */
final class ScopeRequestToWorkspace
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $door): Response
    {
        $teamId = match ($door) {
            'api' => ApiContext::from($request)->team->id,
            'mcp' => McpContext::current()->team->id,
            // Fail closed: a typo in the route definition must not leave a request unscoped.
            default => throw new LogicException("Unknown door [{$door}] for ScopeRequestToWorkspace."),
        };

        return CurrentWorkspace::run($teamId, fn () => $next($request));
    }
}
