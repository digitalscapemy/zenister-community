<?php

namespace App\Actions\Inbox;

use App\Audit\Audit;
use App\Connectors\Inbox\InboxAction;
use App\Inbox\InboxProblem;
use App\Inbox\ThreadActions;
use App\Jobs\Inbox\PerformInboxActionJob;
use App\Models\InboxMessage;
use App\Models\InboxThread;

/**
 * Like, hide or delete one message on its platform. The change shows at
 * once and a job tells the platform; when the platform refuses, the job
 * puts the message back and leaves the reason on it.
 *
 * The caller has checked that the member may do this (inbox:reply).
 */
class ActOnMessage
{
    public function __construct(private ThreadActions $actions) {}

    /**
     * @throws InboxProblem
     */
    public function handle(InboxThread $thread, InboxMessage $message, InboxAction $action): InboxMessage
    {
        if (! in_array($action->capability(), $this->actions->forMessage($thread, $message), true)) {
            throw InboxProblem::notSupported(ucfirst($action->capability()));
        }

        $channel = $thread->channel;

        if ($channel->disconnected_at !== null || $channel->holdReason() === 'reconnect_required') {
            throw InboxProblem::reconnect($channel->name);
        }

        $before = ['liked' => $message->liked, 'hidden' => $message->hidden, 'removed' => $message->removed_at !== null];

        $message->forceFill(match ($action) {
            InboxAction::Like => ['liked' => true],
            InboxAction::Unlike => ['liked' => false],
            InboxAction::Hide => ['hidden' => true],
            InboxAction::Unhide => ['hidden' => false],
            InboxAction::Delete => ['removed_at' => now()],
        });

        $meta = $message->platform_meta ?? [];
        unset($meta['action_error']);
        $message->platform_meta = $meta === [] ? null : $meta;
        $message->save();

        // Deleting someone's words on a platform cannot be taken back: worth a line in the log.
        if ($action === InboxAction::Delete) {
            Audit::record('inbox.message.deleted', $message, ['platform' => $thread->platform, 'kind' => $thread->kind->value], $thread->team);
        }

        PerformInboxActionJob::dispatch($message->id, $action->value, $before);

        return $message;
    }
}
