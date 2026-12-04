<?php

namespace App\Api\Middleware;

use App\Api\ApiContext;
use App\Api\ApiTime;
use App\Api\Problems\Problem;
use App\Api\RateTier;
use App\Billing\UpgradeUrl;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Entitlements\UsageMeter;
use App\Exceptions\PlanLimitReached;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The API's two limits (docs/API.md section 1.9), both owned by the
 * workspace and shared by all of its keys:
 *
 *   - requests per minute, per bucket (`429 rate_limited`), by the
 *     workspace's tier of connected channels (App\Api\RateTier);
 *   - calls per month, from the plan (`429 api_quota_exceeded`).
 *
 * Every response says where the bucket stands in the `RateLimit-*` headers.
 *
 *     ->middleware(ThrottleApi::class)            the standard bucket
 *     ->middleware(ThrottleApi::class.':heavy')   plus the heavy bucket
 *     ->middleware(ThrottleApi::class.':batch_create')
 */
class ThrottleApi
{
    private const WINDOW = 60;

    public function __construct(
        private Entitlements $entitlements,
        private UsageMeter $meter,
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $bucket = 'standard'): Response
    {
        $context = ApiContext::from($request);

        [$limit, $window] = $this->limit($context, $bucket);
        $key = "api:{$context->team->id}:{$bucket}";

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $wait = max(1, RateLimiter::availableIn($key));

            throw new Problem('rate_limited', Response::HTTP_TOO_MANY_REQUESTS, "Too many requests. Try again in {$wait} seconds.", ['bucket' => $bucket], [
                'Retry-After' => (string) $wait,
                ...$this->headers($limit, 0, $wait),
            ]);
        }

        RateLimiter::hit($key, $window);

        // Counted once per request, whatever number of buckets it passes.
        if ($bucket === 'standard') {
            $this->count($context);
        }

        $response = $next($request);

        // An inner bucket that is closer to empty has already written its own.
        $remaining = RateLimiter::remaining($key, $limit);

        if (! $response->headers->has('RateLimit-Limit') || $remaining < (int) $response->headers->get('RateLimit-Remaining')) {
            $response->headers->add($this->headers($limit, $remaining, max(0, RateLimiter::availableIn($key))));
        }

        return $response;
    }

    /**
     * The bucket's limit and window in seconds: a number set in
     * config/api.php wins; otherwise the workspace's tier (App\Api\RateTier).
     *
     * @return array{int, int}
     */
    private function limit(ApiContext $context, string $bucket): array
    {
        $configured = config("api.rate_limits.{$bucket}");

        if ($configured !== null) {
            return [max(1, (int) $configured), self::WINDOW];
        }

        return $bucket === 'heavy'
            ? [RateTier::heavyPerSecond($context->team), 1]
            : [RateTier::perMinute($context->team), self::WINDOW];
    }

    /**
     * One call against the plan's monthly allowance.
     */
    private function count(ApiContext $context): void
    {
        try {
            $this->entitlements->for($context->team)->reserve(Limit::ApiCallsMonthly);
        } catch (PlanLimitReached $e) {
            $resetsAt = $this->meter->periodEnd(team: $context->team);

            throw new Problem('api_quota_exceeded', Response::HTTP_TOO_MANY_REQUESTS, "Your plan's API calls for this month are used up.", [
                'resets_at' => ApiTime::format($resetsAt),
                'used' => $e->used,
                'allowed' => $e->allowed,
                'upgrade_url' => UpgradeUrl::for($context->team),
            ], ['Retry-After' => (string) max(1, (int) now()->diffInSeconds($resetsAt, false))]);
        }
    }

    /**
     * @return array<string, string>
     */
    private function headers(int $limit, int $remaining, int $reset): array
    {
        return [
            'RateLimit-Limit' => (string) $limit,
            'RateLimit-Remaining' => (string) max(0, $remaining),
            'RateLimit-Reset' => (string) $reset,
        ];
    }
}
