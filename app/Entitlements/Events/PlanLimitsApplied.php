<?php

namespace App\Entitlements\Events;

use App\Entitlements\PlanEnforcementResult;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A workspace was brought in line with its plan and something changed:
 * channels were paused or resumed, flows were switched off, posts were held
 * or released (App\Entitlements\PlanEnforcement).
 *
 * Dispatched once per run that changed something, after the changes are
 * committed. Nothing listens to it yet: it is the hook for telling the
 * workspace's owner (in-app notification, email).
 */
final class PlanLimitsApplied
{
    use Dispatchable;

    public function __construct(public int $teamId, public PlanEnforcementResult $result) {}
}
