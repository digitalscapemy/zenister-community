<?php

namespace App\Flows\Steps;

use App\Flows\Template;
use App\Flows\TriggerContext;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Team;
use App\Models\User;
use Closure;

/**
 * Everything one action gets to work with.
 */
final readonly class StepInput
{
    /**
     * @param  array<string, mixed>  $config  The action's settings, as FlowRules stored them.
     * @param  User|null  $actor  The member the flow acts as; null when nobody in the workspace may run it any more.
     * @param  array<string, mixed>  $progress  What an earlier, interrupted try of this action already wrote down.
     * @param  Closure(array<string, mixed>): void  $remember  Writes progress down right away, inside the caller's transaction if there is one.
     */
    public function __construct(
        public Flow $flow,
        public FlowRun $run,
        public Team $team,
        public int $index,
        public array $config,
        public TriggerContext $context,
        public ?User $actor,
        public array $progress,
        private Closure $remember,
    ) {}

    /**
     * Keep something across a crash: the next try of this action gets it as `$progress`.
     *
     * @param  array<string, mixed>  $progress
     */
    public function remember(array $progress): void
    {
        ($this->remember)($progress);
    }

    /**
     * A template of the action with the trigger's variables filled in.
     */
    public function render(string $key): string
    {
        return Template::render((string) ($this->config[$key] ?? ''), $this->context->variables);
    }

    /**
     * The member the flow acts as.
     *
     * @throws StepFailed
     */
    public function actor(): User
    {
        return $this->actor ?? throw new StepFailed('no_actor', 'Nobody in this workspace is allowed to run this flow any more. Save it again as an editor or admin.');
    }
}
