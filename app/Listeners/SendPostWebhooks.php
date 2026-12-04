<?php

namespace App\Listeners;

use App\Events\Posts\PostFailed;
use App\Events\Posts\PostPartiallyPublished;
use App\Events\Posts\PostPublished;
use App\Events\Posts\PostScheduled;
use App\Events\Posts\PostTargetFailed;
use App\Events\Posts\PostTargetPublished;
use App\Models\Post;
use App\Webhooks\WebhookEvents;
use App\Webhooks\WebhookEventType;

/**
 * Turns what the publishing engine announces into webhook events
 * (docs/API.md section 5.2). Every `handle*` method is picked up by
 * Laravel's event discovery, so the engine does not know webhooks exist.
 *
 * Events of a post made with a test API key are sent as well, to the test
 * endpoints only (WebhookEvents decides).
 *
 * WebhookEvents swallows its own failures: a webhook that cannot be queued
 * never gets in the way of publishing.
 */
class SendPostWebhooks
{
    public function __construct(private WebhookEvents $webhooks) {}

    /**
     * Scheduled, or moved to another time. "Publish now" travels the same
     * path but is not a schedule: its outcome is announced instead.
     */
    public function handlePostScheduled(PostScheduled $event): void
    {
        $mode = rescue(fn () => Post::query()->where('team_id', $event->teamId)->whereKey($event->postId)->value('schedule_mode'));

        if ($mode === null || $mode === 'now') {
            return;
        }

        $this->webhooks->postEvent(WebhookEventType::PostScheduled, $event->postId, $event->teamId);
    }

    public function handlePostPublished(PostPublished $event): void
    {
        $this->webhooks->postEvent(WebhookEventType::PostPublished, $event->postId, $event->teamId);
    }

    public function handlePostPartiallyPublished(PostPartiallyPublished $event): void
    {
        $this->webhooks->postEvent(WebhookEventType::PostPartial, $event->postId, $event->teamId);
    }

    public function handlePostFailed(PostFailed $event): void
    {
        $this->webhooks->postEvent(WebhookEventType::PostFailed, $event->postId, $event->teamId);
    }

    public function handlePostTargetPublished(PostTargetPublished $event): void
    {
        $this->webhooks->postTargetEvent(WebhookEventType::PostTargetPublished, $event->targetId, $event->teamId);
    }

    public function handlePostTargetFailed(PostTargetFailed $event): void
    {
        $this->webhooks->postTargetEvent(WebhookEventType::PostTargetFailed, $event->targetId, $event->teamId);
    }
}
