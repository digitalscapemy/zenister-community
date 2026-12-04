<?php

namespace App\Mcp\Http;

use App\Billing\UpgradeUrl;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Exceptions\FeatureNotInPlan;
use App\Mcp\McpContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The plan gate of the MCP server itself. A tool call checks the plan and
 * counts against the month's API calls on its own (App\Mcp\Tools\ZenisterTool);
 * everything else a client sends (`initialize`, `tools/list`, `ping`,
 * notifications, opening or closing a stream) is checked here, so a
 * workspace without MCP cannot even list the tools.
 *
 * Runs after AuthenticateMcp. A request with an `id` is answered with a
 * JSON-RPC error the client can show; anything else with a plain 402.
 */
class EnsureMcpInPlan
{
    /** JSON-RPC: a server-defined error. */
    private const ERROR_CODE = -32002;

    public function __construct(private Entitlements $entitlements) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $method = $request->isMethod('POST') ? $request->json('method') : null;

        if ($method === 'tools/call' || ! app()->bound(McpContext::class)) {
            return $next($request);
        }

        $team = app(McpContext::class)->team;

        try {
            $this->entitlements->for($team)->ensureFeature(Feature::Mcp);
        } catch (FeatureNotInPlan $e) {
            $problem = [
                'code' => $e->code(),
                'status' => FeatureNotInPlan::STATUS,
                'detail' => $e->getMessage(),
                ...$e->context(),
                'upgrade_url' => UpgradeUrl::for($team),
            ];

            $id = $request->json('id');

            if ($request->isMethod('POST') && (is_string($id) || is_int($id))) {
                return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => [
                    'code' => self::ERROR_CODE,
                    'message' => $e->getMessage(),
                    'data' => $problem,
                ]]);
            }

            return response()->json($problem, FeatureNotInPlan::STATUS);
        }

        return $next($request);
    }
}
