<?php

namespace App\Entitlements;

use App\Models\Plan;
use App\Models\Team;

/**
 * The single place that answers "is this team allowed to do X, and how much
 * is left?". Web, API, MCP and jobs all ask here.
 *
 *     $entitlements->for($team)->allows(Feature::Inbox);
 *     $entitlements->for($team)->ensure(Limit::Channels);
 *
 * Bound as a scoped singleton, so answers are cached for the current
 * request or job and never leak into the next one.
 */
class Entitlements
{
    /** @var array<int, TeamEntitlements> */
    private array $resolved = [];

    private ?Plan $defaultPlan = null;

    private bool $defaultPlanLoaded = false;

    public function __construct(private UsageMeter $meter) {}

    /**
     * Get the entitlements of a team.
     */
    public function for(Team $team): TeamEntitlements
    {
        return $this->resolved[$team->id] ??= new TeamEntitlements($team, $this, $this->meter);
    }

    /**
     * The plan new teams are put on, and the fallback for teams without one.
     */
    public function defaultPlan(): ?Plan
    {
        if (! $this->defaultPlanLoaded) {
            $this->defaultPlan = Plan::default();
            $this->defaultPlanLoaded = true;
        }

        return $this->defaultPlan;
    }

    /**
     * Drop what is cached for one team, after its plan or overrides change.
     */
    public function forget(Team|int $team): void
    {
        unset($this->resolved[$team instanceof Team ? $team->id : $team]);
    }

    /**
     * Drop everything cached, after a plan itself changes.
     */
    public function flush(): void
    {
        $this->resolved = [];
        $this->defaultPlan = null;
        $this->defaultPlanLoaded = false;
    }
}
