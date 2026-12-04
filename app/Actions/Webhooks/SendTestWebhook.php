<?php

namespace App\Actions\Webhooks;

use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Exceptions\FeatureNotInPlan;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Webhooks\WebhookEvents;
use App\Webhooks\WebhookEventType;
use App\Webhooks\WebhookInput;
use App\Webhooks\WebhookSamples;
use App\Webhooks\WebhookSender;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * "Send test event" (docs/API.md E67): one sample event, sent right now in
 * this request, never retried. The delivery that comes back holds what the
 * endpoint really answered; an endpoint that fails is not an error here.
 *
 * It works on a paused or disabled endpoint too (that is how a member
 * checks an address before switching it back on), and says nothing about
 * the endpoint's health either way.
 */
class SendTestWebhook
{
    public function __construct(
        private WebhookSender $sender,
        private Entitlements $entitlements,
    ) {}

    /**
     * @param  string|null  $eventType  Default `webhook.test`. Any other event is sent with sample data.
     *
     * @throws AuthorizationException|ValidationException|FeatureNotInPlan
     */
    public function handle(User $actor, WebhookEndpoint $endpoint, ?string $eventType = null): WebhookDelivery
    {
        $team = $endpoint->team;

        WebhookInput::authorize($actor, $team);

        // Webhooks come with API access: a plan without it sends nothing, a test included.
        $this->entitlements->for($team)->ensureFeature(Feature::Api);

        $type = WebhookEventType::tryFrom($eventType ?? WebhookEventType::Test->value);

        if ($type === null) {
            throw ValidationException::withMessages(['event_type' => 'Unknown event.']);
        }

        $eventId = WebhookEvents::newEventId();

        $delivery = WebhookDelivery::query()->create([
            'team_id' => $team->id,
            'webhook_endpoint_id' => $endpoint->id,
            'event_id' => $eventId,
            'event_type' => $type->value,
            'payload' => WebhookEvents::envelope($eventId, $type->value, $team->id, WebhookSamples::for($type), test: true, livemode: $endpoint->livemode),
            'trigger' => WebhookDelivery::TRIGGER_TEST,
            'next_attempt_at' => now(),
        ]);

        Audit::record('webhook.test_sent', $endpoint, ['event_type' => $type->value], $team, $endpoint->displayUrl(), $actor);

        return $this->sender->attempt($delivery->id) ?? $delivery->refresh();
    }
}
