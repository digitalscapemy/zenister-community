<?php

namespace App\Insights;

use App\Entitlements\Limit;
use App\Exceptions\EntitlementException;

/**
 * A report was asked for days the workspace's plan does not reach back to.
 * Renders as a 402 like every other plan limit.
 */
class HistoryLimitExceeded extends EntitlementException
{
    public function __construct(
        public readonly int $allowedDays,
        public readonly string $earliest,
    ) {
        parent::__construct(self::sentence($allowedDays, $earliest));
    }

    /**
     * The sentence shown to people, on the screen and in the 402.
     */
    public static function sentence(int $allowedDays, string $earliest): string
    {
        $days = $allowedDays === 1 ? 'today only' : "the last {$allowedDays} days";

        return "Your plan shows {$days} of insights, back to {$earliest}. Upgrade the workspace's plan to look further back.";
    }

    public function code(): string
    {
        return 'plan_limit_reached';
    }

    public function title(): string
    {
        return 'Plan limit reached';
    }

    /**
     * @return array{limit: string, allowed: int, earliest: string}
     */
    public function context(): array
    {
        return [
            'limit' => Limit::InsightsHistoryDays->apiName(),
            'allowed' => $this->allowedDays,
            'earliest' => $this->earliest,
        ];
    }
}
