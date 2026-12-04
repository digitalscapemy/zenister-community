<?php

namespace App\Audit;

use App\Api\ApiContext;
use App\Mcp\McpContext;
use App\Models\Flow;
use App\Models\User;
use Closure;

/**
 * What a person's action went through when it was not the app itself: an
 * API key, a connected app (MCP client) or a flow. App\Audit\Audit asks
 * here for every entry, so no action has to say it.
 *
 *   - API key: the request passed App\Api\Middleware\AuthenticateApiKey,
 *     which left an ApiContext on the request.
 *   - MCP client: the request passed App\Mcp\Http\AuthenticateMcp, which
 *     bound an McpContext for the request.
 *   - Flow: App\Flows\FlowRunner wraps each step in `AuditVia::flow()`.
 *     A flow can run inside an API or MCP request (a sync queue, a test
 *     run), so it is asked first: the innermost wins.
 *
 * The member behind it (the key's creator, the token's user, the member
 * the flow acts as) stays the entry's `actor_id`.
 */
final class AuditVia
{
    /** @var list<array{flow: Flow, user: User|null}> */
    private static array $flows = [];

    /**
     * @param  string|null  $id  The key, the OAuth client or the flow.
     * @param  string|null  $name  Its name at the time, so the entry still reads once it is gone.
     * @param  User|null  $user  The member it acts as.
     */
    private function __construct(
        public readonly AuditActor $type,
        public readonly ?string $id,
        public readonly ?string $name,
        public readonly ?User $user,
    ) {}

    /**
     * Run `$callback` as a flow: every audit entry written inside it names
     * the flow, also when it throws.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function flow(Flow $flow, ?User $actsAs, Closure $callback): mixed
    {
        self::$flows[] = ['flow' => $flow, 'user' => $actsAs];

        try {
            return $callback();
        } finally {
            array_pop(self::$flows);
        }
    }

    /**
     * What the code that is running right now acts through, or null for a
     * person in the app, /admin, a command or a job.
     */
    public static function current(): ?self
    {
        $flow = self::$flows === [] ? null : self::$flows[count(self::$flows) - 1];

        if ($flow !== null) {
            return new self(AuditActor::Flow, (string) $flow['flow']->getKey(), $flow['flow']->name, $flow['user']);
        }

        $api = ApiContext::current();

        if ($api !== null) {
            return new self(AuditActor::ApiKey, (string) $api->key->getKey(), $api->key->name, $api->actor);
        }

        // Bound per request by AuthenticateMcp. The app runs one request per
        // process (FrankenPHP classic mode), so a binding never outlives its request.
        if (app()->bound(McpContext::class)) {
            $mcp = app(McpContext::class);

            return new self(AuditActor::McpClient, $mcp->clientId, $mcp->clientName, $mcp->user);
        }

        return null;
    }
}
