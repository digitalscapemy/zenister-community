<?php

namespace App\Exceptions;

use App\Entitlements\Feature;

class FeatureNotInPlan extends EntitlementException
{
    public function __construct(public readonly Feature $feature)
    {
        parent::__construct("{$feature->label()} is not included in your plan.");
    }

    public function code(): string
    {
        return 'feature_not_in_plan';
    }

    public function title(): string
    {
        return 'Feature not in plan';
    }

    /**
     * @return array{feature: string}
     */
    public function context(): array
    {
        return [
            'feature' => $this->feature->apiName(),
        ];
    }
}
