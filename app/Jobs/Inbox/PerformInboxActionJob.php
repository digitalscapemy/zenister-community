<?php

namespace App\Jobs\Inbox;

use App\Actions\Inbox\PerformMessageAction;
use App\Connectors\Inbox\InboxAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Like, hide or delete one message on its platform.
 */
class PerformInboxActionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /**
     * @param  array{liked?: bool, hidden?: bool, removed?: bool}  $before
     */
    public function __construct(public string $messageId, public string $action, public array $before = []) {}

    public function handle(PerformMessageAction $perform): void
    {
        $action = InboxAction::tryFrom($this->action);

        if ($action !== null) {
            $perform->handle($this->messageId, $action, $this->before);
        }
    }
}
