<?php

namespace App\Listeners;

use App\Events\Posts\PostTargetFailed;
use App\Events\Posts\PostTargetPublished;
use App\Flows\Contracts\InboxGateway;
use App\Flows\Contracts\IncomingMessage;
use App\Flows\FlowEngine;
use App\Flows\InboxAccess;
use App\Flows\TriggerContexts;
use App\Flows\TriggerType;
use App\Models\Channel;
use App\Models\PostTarget;
use App\Models\Team;
use Throwable;

/**
 * Turns what the publishing engine and the Inbox announce into flow
 * triggers. The `handle*` methods with an event class are picked up by
 * Laravel's event discovery, so neither knows Flows exists.
 *
 * Nothing here may get in the way of publishing or of taking a message in:
 * every failure is reported and swallowed. The run itself is carried out
 * by a worker afterwards (FlowRunner).
 */
class TriggerFlows
{
    public function __construct(private FlowEngine $engine, private InboxGateway $inbox, private InboxAccess $access) {}

    /**
     * "A post is published": once per channel the post went out on.
     */
    public function handlePostTargetPublished(PostTargetPublished $event): void
    {
        $this->target($event->targetId, $event->teamId, TriggerType::PostPublished);
    }

    /**
     * "A post fails": once per channel, when nothing more is tried by itself.
     */
    public function handlePostTargetFailed(PostTargetFailed $event): void
    {
        $this->target($event->targetId, $event->teamId, TriggerType::PostFailed);
    }

    /**
     * "A comment or message has a keyword": any event that implements
     * IncomingMessage, whatever its class.
     */
    public function handleIncomingMessage(IncomingMessage $message): void
    {
        $this->guarded(function () use ($message) {
            // Our own words never set a flow off: not the channel's, not a flow's.
            if ($message->fromSelf() || $message->sentByFlow() || trim($message->text()) === '') {
                return;
            }

            $team = Team::query()->find($message->teamId());
            $channel = $team === null ? null : Channel::query()->where('team_id', $team->id)->find($message->channelId());

            // A workspace whose plan has no Inbox has no flows that listen to it.
            if ($team !== null && $channel !== null && $this->access->allowed($team)) {
                $this->engine->fire($team, TriggerContexts::forMessage($message, $channel));
            }
        });
    }

    /**
     * `App\Events\Inbox\MessageReceived` (registered by name in
     * FlowsServiceProvider, so it works whether or not the class exists):
     * an event that carries IDs only. The message is read through the
     * InboxGateway.
     */
    public function handleInboxEvent(object $event): void
    {
        // An event that is itself the message was already handled above.
        if ($event instanceof IncomingMessage) {
            return;
        }

        $this->guarded(function () use ($event) {
            $teamId = $event->teamId ?? null;
            $threadId = $event->threadId ?? null;
            $messageId = $event->messageId ?? null;

            if (! is_int($teamId) || ! is_string($threadId) || ! is_string($messageId) || ! $this->inbox->available()) {
                return;
            }

            $message = $this->inbox->message($teamId, $threadId, $messageId);

            if ($message !== null) {
                $this->handleIncomingMessage($message);
            }
        });
    }

    private function target(string $targetId, int $teamId, TriggerType $type): void
    {
        $this->guarded(function () use ($targetId, $teamId, $type) {
            $target = PostTarget::query()
                ->where('team_id', $teamId)
                ->with(['post.team', 'channel'])
                ->find($targetId);

            // A post made with a test API key is a simulation: it sets nothing off.
            if ($target === null || ! $target->post->livemode) {
                return;
            }

            $this->engine->fire($target->post->team, TriggerContexts::forTarget($target, $target->post, $target->channel, $type));
        });
    }

    private function guarded(callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
