<?php

namespace App\Actions\Webhooks;

use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Exceptions\FeatureNotInPlan;
use App\Exceptions\Webhooks\InvalidWebhookState;
use App\Jobs\DeliverWebhookJob;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Webhooks\WebhookInput;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * "Resend" (docs/API.md E66): the same event again, byte for byte, with
 * its original `webhook-id` and a fresh timestamp. A new delivery is added
 * to the log and goes through the normal retry schedule; the old one stays
 * as it was.
 */
class RedeliverWebhook
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * @throws AuthorizationException|InvalidWebhookState|FeatureNotInPlan
     */
    public function handle(User $actor, WebhookDelivery $delivery): WebhookDelivery
    {
        $endpoint = $delivery->endpoint;
        $team = $endpoint->team;

        WebhookInput::authorize($actor, $team);

        // Webhooks come with API access: a plan without it sends nothing, a resend included.
        $this->entitlements->for($team)->ensureFeature(Feature::Api);

        if (! $endpoint->isEnabled()) {
            throw new InvalidWebhookState('Enable this endpoint before sending an event to it again.');
        }

        $copy = WebhookDelivery::query()->create([
            'team_id' => $team->id,
            'webhook_endpoint_id' => $endpoint->id,
            'event_id' => $delivery->event_id,
            'event_type' => $delivery->event_type,
            'payload' => $delivery->payload,
            'trigger' => WebhookDelivery::TRIGGER_REDELIVERY,
            'next_attempt_at' => now(),
        ]);

        Audit::record('webhook.redelivered', $endpoint, ['event_id' => $delivery->event_id, 'event_type' => $delivery->event_type], $team, $endpoint->displayUrl(), $actor);

        DeliverWebhookJob::dispatch($copy->id)->afterCommit();

        return $copy;
    }
}
