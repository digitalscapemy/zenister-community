<?php

namespace App\Listeners;

use App\Events\Inbox\MessageReceived;
use App\Events\Inbox\ReplyFailed;
use App\Webhooks\WebhookEvents;
use App\Webhooks\WebhookEventType;
use stdClass;

/**
 * Turns what the inbox announces into webhook events (docs/API.md section
 * 5.2): `thread.created` and `message.received` for something a person
 * wrote, `message.failed` for a reply its platform refused. Every `handle*`
 * method is picked up by Laravel's event discovery, so the inbox does not
 * know webhooks exist.
 *
 * `thread.updated` is not here: nothing announces a status or owner change
 * as an event, so App\Actions\Inbox\UpdateThread calls WebhookEvents itself.
 *
 * Flows dispatches its own stand-ins under the names of these events
 * (App\Providers\FlowsServiceProvider listens by name, and its tests fire
 * plain objects), so each method also accepts any object and only acts on
 * the real event class.
 *
 * WebhookEvents swallows its own failures: a webhook that cannot be queued
 * never gets in the way of storing a message.
 */
class SendInboxWebhooks
{
    public function __construct(private WebhookEvents $webhooks) {}

    public function handleMessageReceived(MessageReceived|stdClass $event): void
    {
        if (! $event instanceof MessageReceived) {
            return;
        }

        // The conversation first, so a receiver that builds its own list has it before its first message.
        if ($event->newThread) {
            $this->webhooks->threadCreated($event->teamId, $event->threadId);
        }

        $this->webhooks->messageEvent(WebhookEventType::MessageReceived, $event->teamId, $event->messageId);
    }

    public function handleReplyFailed(ReplyFailed|stdClass $event): void
    {
        if (! $event instanceof ReplyFailed) {
            return;
        }

        $this->webhooks->messageEvent(WebhookEventType::MessageFailed, $event->teamId, $event->messageId);
    }
}
