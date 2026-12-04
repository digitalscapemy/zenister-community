<?php

namespace App\Mcp\Tools;

use App\Api\Problems\Problem;
use App\Billing\UpgradeUrl;
use App\Connectors\Runtime\ConnectorException;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Exceptions\EntitlementException;
use App\Exceptions\MediaProblem;
use App\Exceptions\Posts\PostException;
use App\Exceptions\Posts\PostValidationFailed;
use App\Exceptions\Webhooks\InvalidWebhookState;
use App\Inbox\InboxProblem;
use App\Mcp\McpContext;
use App\Mcp\Support\Compact;
use App\Mcp\Support\ToolError;
use App\Models\Post;
use App\Posts\PostPresenter;
use App\Support\UnsafeUrlException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * Base of every Zenister tool. A tool says which scope it needs (`$scope`)
 * and does its work in `run()`; this class does what is the same for all:
 *
 *   1. the request must be an authenticated MCP request (McpContext);
 *   2. the token must carry the tool's scope;
 *   3. the workspace's plan must include MCP, and the call is counted
 *      against the plan's API calls for the month;
 *   4. every refusal, from here or from the app's actions, becomes a tool
 *      result with `isError: true` and a problem the agent can act on:
 *      `{ code, status, detail, ... }` (docs/API.md section 6.3).
 *
 * To add a tool: extend this, set `$name`, `$description` and `$scope`,
 * write `schema()` and `run()`, and list the class in ZenisterServer.
 * Role checks belong to the app's actions and App\Posts\PostAccess; a tool
 * only adds one where there is no action to ask.
 */
abstract class ZenisterTool extends Tool
{
    /** The scope the token needs (App\Mcp\OAuth\Scopes). */
    protected string $scope;

    final public function handle(Request $request): ResponseFactory
    {
        try {
            $context = McpContext::current();
            $context->requireScope($this->scope);

            $plan = app(Entitlements::class)->for($context->team);
            $plan->ensureFeature(Feature::Mcp);
            $plan->reserve(Limit::ApiCallsMonthly);

            return $this->run($request, $context);
        } catch (Throwable $e) {
            return self::problem($e);
        }
    }

    abstract protected function run(Request $request, McpContext $context): ResponseFactory;

    /**
     * A successful answer: one sentence for the model, and the data both as
     * structured content and as JSON text for clients that only read text.
     *
     * @param  array<string, mixed>  $data
     */
    protected function ok(string $summary, array $data): ResponseFactory
    {
        return Response::make([
            Response::text($summary),
            ...Response::structured($data)->responses()->all(),
        ])->withStructuredContent($data);
    }

    /**
     * The plan gate of the Inbox and of Insights (`feature_not_in_plan`).
     *
     * @throws EntitlementException
     */
    protected function requireFeature(McpContext $context, Feature $feature): void
    {
        app(Entitlements::class)->for($context->team)->ensureFeature($feature);
    }

    /**
     * The post an agent named, looked up inside the token's workspace.
     * Posts a test API key made are not there for MCP, as in list_posts:
     * every tool acts for real.
     *
     * @throws ToolError not_found
     */
    protected function post(McpContext $context, mixed $id): Post
    {
        $post = is_string($id) && Str::isUuid($id)
            ? Post::query()->where('team_id', $context->team->id)->where('livemode', true)->find(strtolower($id))
            : null;

        return $post ?? throw new ToolError('not_found', 'No post with that post_id exists in this workspace.', 404);
    }

    /**
     * A post as tools answer with it, read fresh.
     *
     * @return array<string, mixed>
     */
    protected function present(McpContext $context, Post $post, bool $brief = false): array
    {
        $post->unsetRelations();

        return Compact::post(app(PostPresenter::class)->one($post, $context->access()), $context->team, $brief);
    }

    /**
     * @param  array<string, mixed>  $problem
     */
    private static function error(array $problem): ResponseFactory
    {
        return Response::make([
            Response::error((string) $problem['detail']),
            ...Response::structured($problem)->responses()->all(),
        ])->withStructuredContent($problem);
    }

    /**
     * Any refusal as a problem object. Expected outcomes keep their own
     * code and sentence; anything else is reported and hidden.
     */
    private static function problem(Throwable $e): ResponseFactory
    {
        if ($e instanceof ToolError) {
            return self::error($e->toArray());
        }

        if ($e instanceof ValidationException) {
            $errors = [];

            foreach ($e->errors() as $field => $messages) {
                $errors[] = ['field' => $field, 'message' => (string) ($messages[0] ?? 'Invalid.')];
            }

            return self::error([
                'code' => 'validation_failed',
                'status' => 422,
                'detail' => count($errors) === 1 ? "{$errors[0]['field']}: {$errors[0]['message']}" : count($errors).' fields are not valid.',
                'errors' => $errors,
            ]);
        }

        if ($e instanceof PostValidationFailed) {
            return self::error([
                'code' => $e->errorCode(),
                'status' => $e->status(),
                'detail' => 'The post does not fit its channels, so nothing was scheduled or published. '.Compact::validationSummary($e->report),
                ...Compact::validation($e->report),
            ]);
        }

        if ($e instanceof PostException) {
            return self::error(['code' => $e->errorCode(), 'status' => $e->status(), 'detail' => $e->getMessage(), ...$e->context()]);
        }

        if ($e instanceof EntitlementException) {
            return self::error([
                'code' => $e->code(),
                'status' => EntitlementException::STATUS,
                'detail' => $e->getMessage(),
                ...$e->context(),
                // Where the user changes the plan: the agent passes it on, it cannot upgrade anything itself.
                'upgrade_url' => app()->bound(McpContext::class) ? UpgradeUrl::for(app(McpContext::class)->team) : $e->upgradeUrl(),
            ]);
        }

        if ($e instanceof InboxProblem) {
            return self::error([
                'code' => $e->problem === 'forbidden' ? 'role_forbidden' : $e->problem,
                'status' => $e->status,
                'detail' => $e->getMessage(),
            ]);
        }

        // What the links shared with the public API refuse (App\Api\Links, App\Api\UploadLinks).
        if ($e instanceof Problem) {
            return self::error(['code' => $e->problem, 'status' => $e->status, 'detail' => $e->getMessage(), ...$e->extra]);
        }

        if ($e instanceof InvalidWebhookState) {
            return self::error(['code' => $e->errorCode(), 'status' => 409, 'detail' => $e->getMessage()]);
        }

        if ($e instanceof MediaProblem) {
            return self::error(['code' => $e->problem, 'status' => $e->status, 'detail' => $e->getMessage(), ...$e->context]);
        }

        if ($e instanceof AuthorizationException) {
            return self::error(['code' => 'role_forbidden', 'status' => 403, 'detail' => $e->getMessage()]);
        }

        if ($e instanceof ModelNotFoundException) {
            return self::error(['code' => 'not_found', 'status' => 404, 'detail' => 'That does not exist in this workspace.']);
        }

        if ($e instanceof UnsafeUrlException) {
            return self::error(['code' => 'unsafe_url', 'status' => 422, 'detail' => $e->getMessage()]);
        }

        if ($e instanceof ConnectorException) {
            return self::error(['code' => 'platform_error', 'status' => 424, 'detail' => $e->getMessage()]);
        }

        report($e);

        return self::error([
            'code' => 'internal_error',
            'status' => 500,
            'detail' => 'Something went wrong on our side. Try again in a moment.',
            ...(config('app.debug') ? ['exception' => $e::class.': '.$e->getMessage()] : []),
        ]);
    }
}
