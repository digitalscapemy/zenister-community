<?php

namespace App\Flows\Steps;

use App\Flows\TriggerContext;
use Carbon\CarbonImmutable;

/**
 * One kind of action. A step calls the same actions a member would use
 * (App\Actions\Posts, the connectors, notifications), as the member the
 * flow acts for, so permissions, plan limits and validation are the same.
 */
interface Step
{
    /**
     * The earliest moment the action may run because of what it is ("post
     * again after 24 hours"), or null when it can run at once. The
     * action's own "wait first" is added by the runner.
     *
     * @param  array<string, mixed>  $config
     */
    public function notBefore(array $config, TriggerContext $context): ?CarbonImmutable;

    /**
     * Do it.
     *
     * @return array<string, mixed> What was done, for the run history (`post_id`, `notified`, ...).
     *
     * @throws StepFailed
     */
    public function run(StepInput $input): array;
}
