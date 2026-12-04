<?php

namespace App\Webhooks;

use App\Enums\WebhookDeliveryStatus;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;

/**
 * The JSON shape of an endpoint and of a delivery: docs/API.md section
 * 4.14, for the settings page and later for the REST API. Mirrored by
 * `resources/js/features/webhooks/types.ts`.
 *
 * The secret is never in here. Whoever just made or rotated it reads
 * `$endpoint->secret` and shows it once.
 */
final class WebhookPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function endpoint(WebhookEndpoint $endpoint): array
    {
        return [
            'id' => $endpoint->id,
            'url' => $endpoint->url,
            'description' => $endpoint->description,
            'status' => $endpoint->status->value,
            'disabled_reason' => $endpoint->disabled_reason,
            'events' => $endpoint->events,
            'channel_ids' => $endpoint->channel_ids,
            // False = a test endpoint: it only hears about objects made with a test API key.
            'livemode' => $endpoint->livemode,
            'last_success_at' => $endpoint->last_success_at?->toIso8601String(),
            'last_failure_at' => $endpoint->last_failure_at?->toIso8601String(),
            'consecutive_failures' => $endpoint->consecutive_failures,
            // Set while an old secret still signs next to the new one.
            'previous_secret_expires_at' => $endpoint->previous_secret_expires_at?->isFuture()
                ? $endpoint->previous_secret_expires_at->toIso8601String()
                : null,
            'created_at' => $endpoint->created_at?->toIso8601String(),
            'updated_at' => $endpoint->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function delivery(WebhookDelivery $delivery): array
    {
        return [
            'id' => $delivery->id,
            'webhook_id' => $delivery->webhook_endpoint_id,
            'event_id' => $delivery->event_id,
            'event_type' => $delivery->event_type,
            'trigger' => $delivery->trigger,
            'status' => $delivery->status->value,
            // Attempts made so far; `pending` with attempts means a retry is waiting.
            'attempt' => $delivery->attempts,
            'response_status' => $delivery->response_status,
            'response_body_preview' => $delivery->response_excerpt,
            'duration_ms' => $delivery->duration_ms,
            'error' => $delivery->error,
            'next_attempt_at' => $delivery->status === WebhookDeliveryStatus::Pending
                ? $delivery->next_attempt_at?->toIso8601String()
                : null,
            'last_attempt_at' => $delivery->last_attempt_at?->toIso8601String(),
            'created_at' => $delivery->created_at?->toIso8601String(),
        ];
    }
}
