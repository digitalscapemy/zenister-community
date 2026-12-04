<?php

namespace App\Connectors\Runtime;

/**
 * What the finished steps of a target returned, keyed by step. The engine
 * stores it with the target, so a publish can resume after a crash.
 */
final readonly class Checkpoint
{
    /**
     * @param  array<string, array<string, mixed>>  $done  Step key => the data of its `StepResult::done()`.
     */
    public function __construct(public array $done = []) {}

    public function has(string $step): bool
    {
        return array_key_exists($step, $this->done);
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $step): array
    {
        return $this->done[$step] ?? [];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function with(string $step, array $data): self
    {
        return new self([...$this->done, $step => $data]);
    }
}
