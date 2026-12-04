<?php

namespace App\Connectors\Runtime;

/**
 * One step of publishing a target (upload a file, create a container,
 * publish it). The engine runs steps one at a time and checkpoints each.
 */
final readonly class Step
{
    /**
     * @param  string  $key  Stable between calls of `plan()` for the same request (e.g. "upload:0", "publish").
     * @param  bool  $repeatable  False = running it twice could post twice; after an unknown outcome the engine calls `reconcile()` instead.
     * @param  array<string, mixed>  $payload  What the step needs besides the request.
     */
    public function __construct(
        public string $key,
        public bool $repeatable = true,
        public array $payload = [],
    ) {}
}
