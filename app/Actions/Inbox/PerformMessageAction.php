<?php

namespace App\Actions\Inbox;

use App\Actions\Engine\RefreshChannelToken;
use App\Connectors\Inbox\InboxAction;
use App\Connectors\Runtime\ConnectorException;
use App\Inbox\InboxSources;
use App\Inbox\ThreadActions;
use App\Models\InboxMessage;

/**
 * Tell the platform about a like, a hide or a delete that the inbox
 * already shows. Refused = the message goes back to how it was, with the
 * connector's sentence on it for the person to read.
 */
class PerformMessageAction
{
    public function __construct(
        private InboxSources $sources,
        private ThreadActions $actions,
        private RefreshChannelToken $tokens,
    ) {}

    /**
     * @param  array{liked?: bool, hidden?: bool, removed?: bool}  $before  The message before the action, to put back on failure.
     */
    public function handle(string $messageId, InboxAction $action, array $before = []): void
    {
        $message = InboxMessage::query()->with('thread.channel')->find($messageId);

        if ($message === null || $message->external_id === null) {
            return;
        }

        $thread = $message->thread;
        $source = $this->sources->source($thread->platform);

        try {
            if ($source === null) {
                throw new \RuntimeException('The inbox is switched off for this platform.');
            }

            $meta = $source->inboxAct($this->tokens->freshContext($thread->channel), $this->actions->target($thread, $message), $action);
        } catch (ConnectorException|\RuntimeException $e) {
            $message->forceFill([
                'liked' => $before['liked'] ?? $message->liked,
                'hidden' => $before['hidden'] ?? $message->hidden,
                'removed_at' => ($before['removed'] ?? false) ? $message->removed_at : null,
                'platform_meta' => [...($message->platform_meta ?? []), 'action_error' => $e->getMessage()],
            ])->save();

            return;
        }

        if ($meta !== []) {
            $merged = array_filter([...($message->platform_meta ?? []), ...$meta], fn ($value) => $value !== null);

            $message->forceFill(['platform_meta' => $merged === [] ? null : $merged])->save();
        }
    }
}
