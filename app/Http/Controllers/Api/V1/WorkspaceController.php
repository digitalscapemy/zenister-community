<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiTime;
use App\Api\Input;
use App\Api\PublicId;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Entitlements\UsageMeter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The workspace a credential belongs to, and its usage against the plan
 * (docs/API.md section 4.1).
 */
class WorkspaceController extends ApiController
{
    /**
     * E01 · `GET /workspace`. Always tells which workspace the key works in.
     */
    public function show(Request $request): JsonResponse
    {
        Input::query($request, []);

        $context = $this->context($request);
        $key = $context->key;

        return response()->json([
            'id' => PublicId::encode(PublicId::WORKSPACE, $context->team->id),
            'name' => $context->team->name,
            'timezone' => $context->team->timezone,
            'locale' => 'en',
            'now' => ApiTime::format(now()),
            'credential' => [
                'type' => 'api_key',
                'id' => PublicId::encode(PublicId::API_KEY, $key->id),
                'name' => $key->name,
                'livemode' => $key->livemode,
                'scopes' => $key->scopes,
                'sets' => null,
                'expires_at' => ApiTime::format($key->expires_at),
            ],
            'created_at' => ApiTime::format($context->team->created_at),
        ]);
    }

    /**
     * E02 · `GET /usage`. The same meters the app shows, from the same
     * Entitlements service. `allowed: null` = no limit. `limits` holds what
     * is counted; `plan.insights_history_days` is a ceiling with no usage.
     */
    public function usage(Request $request, Entitlements $entitlements, UsageMeter $meter): JsonResponse
    {
        Input::query($request, []);

        $summary = $entitlements->for($this->context($request)->team)->summary();

        // Meters only: a limit that counts nothing (how far back insights go) is a property of the plan.
        $limits = [];
        $ceilings = [];

        foreach (Limit::cases() as $limit) {
            $entry = $summary['limits'][$limit->apiName()] ?? null;

            if ($entry === null) {
                continue;
            }

            if ($limit->tracksUsage()) {
                $limits[$limit->apiName()] = ['used' => $entry['used'], 'allowed' => $entry['allowed']];
            } else {
                $ceilings[$limit->apiName()] = $entry['allowed'];
            }
        }

        return response()->json([
            'plan' => $summary['plan'] === null ? null : [
                'name' => $summary['plan']['name'],
                'status' => $summary['plan']['status'],
                'trial_ends_at' => ApiTime::fromIso($summary['plan']['trial_ends_at']),
                'current_period_ends_at' => ApiTime::fromIso($summary['plan']['current_period_ends_at']),
                // `insights_history_days`: how far back insights go on this plan; null = no limit.
                ...$ceilings,
            ],
            'period' => [
                // The workspace's own calendar month: counters start again at its midnight.
                'from' => ApiTime::format($meter->periodEnd(team: $this->context($request)->team)->subMonth()),
                'to' => ApiTime::format($meter->periodEnd(team: $this->context($request)->team)),
            ],
            'limits' => $limits,
            'features' => $summary['features'],
        ]);
    }
}
