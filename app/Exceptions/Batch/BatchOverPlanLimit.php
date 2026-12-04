<?php

namespace App\Exceptions\Batch;

use App\Entitlements\Limit;
use App\Exceptions\EntitlementException;
use Carbon\CarbonImmutable;

/**
 * The rows of a batch need more posts in a month than the plan has left
 * (402). Nothing was scheduled. `months` says how far over each month is.
 */
class BatchOverPlanLimit extends EntitlementException
{
    /**
     * @param  list<array{month: string, needed: int, remaining: int, allowed: int}>  $months  Only the months that do not fit.
     */
    public function __construct(public readonly array $months)
    {
        $first = $months[0];
        $name = CarbonImmutable::parse($first['month'])->format('F Y');

        parent::__construct(sprintf(
            'This batch needs %s %s in %s, and your plan has %s left. Remove rows, move them to another month, or upgrade.',
            number_format($first['needed']),
            $first['needed'] === 1 ? 'post' : 'posts',
            $name,
            number_format($first['remaining']),
        ));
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
     * @return array{limit: string, months: list<array{month: string, needed: int, remaining: int, allowed: int}>}
     */
    public function context(): array
    {
        return [
            'limit' => Limit::PostsMonthly->apiName(),
            'months' => $this->months,
        ];
    }
}
