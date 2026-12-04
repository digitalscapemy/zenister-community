<?php

namespace App\Exceptions;

use App\Entitlements\Limit;

class PlanLimitReached extends EntitlementException
{
    public function __construct(
        public readonly Limit $limit,
        public readonly int $used,
        public readonly int $allowed,
    ) {
        parent::__construct("Your plan's limit for {$limit->label()} has been reached.");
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
     * @return array{limit: string, used: int, allowed: int}
     */
    public function context(): array
    {
        return [
            'limit' => $this->limit->apiName(),
            'used' => $this->used,
            'allowed' => $this->allowed,
        ];
    }
}
