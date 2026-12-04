<?php

namespace App\Connectors\Runtime;

/**
 * The ordered steps that publish one target. The last step must answer
 * `StepResult::published()`.
 */
final readonly class StepPlan
{
    /** @var list<Step> */
    public array $steps;

    public function __construct(Step ...$steps)
    {
        $this->steps = array_values($steps);
    }

    public static function single(string $key = 'publish', bool $repeatable = false): self
    {
        return new self(new Step($key, $repeatable));
    }
}
