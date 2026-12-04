<?php

namespace App\Exceptions\Posts;

/**
 * A status change the state machine does not allow (409).
 */
class InvalidTransition extends InvalidPostState
{
    public function __construct(public readonly string $from, public readonly string $to)
    {
        parent::__construct("A post that is {$from} cannot become {$to}.");
    }

    public function context(): array
    {
        return ['from' => $this->from, 'to' => $this->to];
    }
}
