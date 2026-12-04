<?php

namespace App\Flows\Steps;

use RuntimeException;

/**
 * An action of a flow could not be done. The message is shown to members
 * in the run history, so it is a sentence a person can act on and never
 * holds a secret.
 */
final class StepFailed extends RuntimeException
{
    /**
     * @param  string  $reason  A stable word for the kind of failure: `plan_limit`, `not_supported`, `platform_error`, ...
     * @param  array<string, mixed>  $output  What the action did get done (a draft it left behind).
     * @param  bool  $retryable  Worth trying again by itself a little later.
     */
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly array $output = [],
        public readonly bool $retryable = false,
    ) {
        parent::__construct($message);
    }
}
