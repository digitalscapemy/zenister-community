<?php

namespace App\Api\Middleware;

use App\Api\ApiContext;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Exceptions\FeatureNotInPlan;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The plan gate of an endpoint group (docs/API.md section 1.3): the Inbox
 * and Insights are plan features, and a workspace without one is answered
 * `402 feature_not_in_plan`. Runs after RequireScope, so a key without the
 * scope learns nothing about the plan.
 *
 *     ->middleware(RequireFeature::using(Feature::Inbox))
 */
class RequireFeature
{
    public function __construct(private Entitlements $entitlements) {}

    public static function using(Feature $feature): string
    {
        return self::class.':'.$feature->value;
    }

    /**
     * @param  Closure(Request): (Response)  $next
     *
     * @throws FeatureNotInPlan
     */
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $this->entitlements->for(ApiContext::from($request)->team)->ensureFeature(Feature::from($feature));

        return $next($request);
    }
}
