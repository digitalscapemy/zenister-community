<?php

namespace App\Console\Commands;

use App\Actions\Engine\DispatchDueTargets;
use App\Actions\Engine\TargetHolds;
use App\Entitlements\PlanEnforcement;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('posts:dispatch')]
#[Description('Queue a publish job for every post target that is due, and release held targets whose channel is back or whose plan has room again')]
class DispatchPosts extends Command
{
    /**
     * Runs every minute (routes/console.php). Safe to run more than once at
     * the same moment: every target is claimed exactly once.
     */
    public function handle(TargetHolds $holds, PlanEnforcement $plans, DispatchDueTargets $dispatch): int
    {
        // Posts that wait for a channel, and posts that wait for the plan's monthly allowance.
        $released = $holds->sweep() + $plans->sweepPostHolds();
        $dispatched = $dispatch->handle();

        $this->info("Dispatched {$dispatched} target(s); released {$released} held target(s).");

        return self::SUCCESS;
    }
}
