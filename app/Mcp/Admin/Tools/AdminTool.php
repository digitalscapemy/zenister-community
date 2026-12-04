<?php

namespace App\Mcp\Admin\Tools;

use App\Billing\Exceptions\BillingException;
use App\Mcp\Admin\AdminMcpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ToolError;
use App\Support\UnsafeUrlException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use LogicException;
use Throwable;

/**
 * Base of every tool of the superadmin MCP server (`/mcp/admin`).
 *
 *   1. the request must be an authenticated admin MCP request
 *      (AdminMcpContext, bound by AuthenticateAdminMcp, which also checks
 *      the person is a superadmin on every request);
 *   2. the token must carry `admin:use`;
 *   3. every refusal becomes a tool result with `isError: true` and a
 *      problem `{ code, status, detail, ... }`, as on the workspace server.
 *
 * No plan entitlement and no API-call counting: this is staff access.
 *
 * Writes record an audit entry as the admin (`Audit::admin`), with the same
 * action names /admin uses for the same change. Destructive tools take a
 * required `confirm: true` (see `requireConfirm()`).
 */
abstract class AdminTool extends Tool
{
    final public function handle(Request $request): ResponseFactory
    {
        try {
            $context = AdminMcpContext::current();

            if (! in_array(Scopes::ADMIN, $context->scopes, true)) {
                throw new ToolError('insufficient_scope', 'This connection is not an admin connection.', 403, ['required_scope' => Scopes::ADMIN]);
            }

            return $this->run($request, $context);
        } catch (Throwable $e) {
            return self::problem($e);
        }
    }

    abstract protected function run(Request $request, AdminMcpContext $context): ResponseFactory;

    /**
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
     * The `confirm` argument of a destructive tool.
     *
     * @return array<string, mixed>
     */
    protected static function confirmSchema(JsonSchema $schema, string $what): array
    {
        return [
            'confirm' => $schema->boolean()
                ->description("Must be true. Only send it after the user clearly agreed to {$what}.")
                ->required(),
        ];
    }

    /**
     * @throws ToolError confirmation_required
     */
    protected static function requireConfirm(Request $request, string $what): void
    {
        if ($request->get('confirm') !== true) {
            throw new ToolError('confirmation_required', "Nothing was done. Ask the user to confirm that they want to {$what}, then call again with confirm: true.", 422);
        }
    }

    /**
     * `page` and `limit` arguments, as the list tools take them.
     *
     * @return array<string, mixed>
     */
    protected static function pageSchema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->integer()->description('Page number, from 1. Default 1.'),
            'limit' => $schema->integer()->description('How many per page, 1 to 100. Default 25.'),
        ];
    }

    /**
     * One page of a query, with `has_more`.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  callable(TModel): array<string, mixed>  $present
     * @return array{data: list<array<string, mixed>>, page: int, has_more: bool}
     */
    protected static function page(Builder $query, Request $request, callable $present): array
    {
        $page = max(1, (int) ($request->get('page') ?? 1));
        $limit = min(100, max(1, (int) ($request->get('limit') ?? 25)));

        $rows = $query->forPage($page, $limit + 1)->get();
        $hasMore = $rows->count() > $limit;

        return [
            'data' => array_values($rows->take($limit)->map(fn ($row) => $present($row))->all()),
            'page' => $page,
            'has_more' => $hasMore,
        ];
    }

    /**
     * An ISO 8601 date or instant, or null.
     *
     * @throws ToolError validation_failed
     */
    protected static function time(mixed $value, string $field): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (Throwable) {
            throw new ToolError('validation_failed', "{$field} is not a date. Use ISO 8601, for example 2026-12-01T09:00:00+08:00.", 422);
        }
    }

    protected static function iso(mixed $time): ?string
    {
        return $time instanceof \DateTimeInterface ? Carbon::instance($time)->utc()->toIso8601String() : null;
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

        if ($e instanceof ModelNotFoundException) {
            return self::error(['code' => 'not_found', 'status' => 404, 'detail' => 'That does not exist.']);
        }

        if ($e instanceof BillingException) {
            return self::error(['code' => 'billing_error', 'status' => 409, 'detail' => $e->getMessage()]);
        }

        if ($e instanceof UnsafeUrlException) {
            return self::error(['code' => 'unsafe_url', 'status' => 422, 'detail' => $e->getMessage()]);
        }

        // What the app's own admin actions and helpers refuse with a sentence.
        if ($e instanceof InvalidArgumentException || $e::class === LogicException::class) {
            return self::error(['code' => 'refused', 'status' => 422, 'detail' => $e->getMessage()]);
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
