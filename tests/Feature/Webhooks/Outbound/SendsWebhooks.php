<?php

namespace Tests\Feature\Webhooks\Outbound;

use App\Entitlements\Feature;
use App\Models\Team;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Webhooks\WebhookEvents;
use App\Webhooks\WebhookEventType;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Posts\Support\BuildsPosts;

/**
 * Shared setup for the outbound webhook tests: a workspace whose plan
 * includes API access, endpoints, and deliveries that are ready to send.
 * Nothing here may reach a real address: stray requests fail the test.
 */
trait SendsWebhooks
{
    use BuildsPosts;

    /**
     * Fake DNS (every host is public unless a test says otherwise), refuse
     * real HTTP, remove the jitter, and put the workspace on a plan with
     * API access.
     */
    public function setUpWebhooks(Team $team): void
    {
        $this->fakeDns();
        Http::preventStrayRequests();
        config(['webhooks.jitter' => 0]);
        $this->withApiAccess($team);
    }

    public function withApiAccess(Team $team, bool $allowed = true): void
    {
        $this->planFor($team, [Feature::Api->value => $allowed]);
        app()->forgetScopedInstances();
    }

    /**
     * @param  list<string>  $events
     * @param  array<string, mixed>  $attributes
     */
    public function endpoint(Team $team, array $events = ['*'], array $attributes = []): WebhookEndpoint
    {
        return WebhookEndpoint::factory()->events($events)->create(['team_id' => $team->id, ...$attributes]);
    }

    /**
     * A delivery that is due now, as the fan-out writes it.
     *
     * @param  array<string, mixed>  $data
     */
    public function delivery(WebhookEndpoint $endpoint, string $type = 'post.published', array $data = ['post' => ['id' => 'p1']], string $trigger = WebhookDelivery::TRIGGER_EVENT): WebhookDelivery
    {
        $eventId = WebhookEvents::newEventId();

        return WebhookDelivery::query()->create([
            'team_id' => $endpoint->team_id,
            'webhook_endpoint_id' => $endpoint->id,
            'event_id' => $eventId,
            'event_type' => $type,
            'payload' => WebhookEvents::envelope($eventId, $type, $endpoint->team_id, $data),
            'trigger' => $trigger,
            'next_attempt_at' => now(),
        ]);
    }

    public function emit(Team $team, WebhookEventType $type = WebhookEventType::PostPublished, array $channelIds = []): ?string
    {
        return app(WebhookEvents::class)->emit($team->id, $type, ['hello' => 'world'], $channelIds);
    }

    /**
     * The deliveries of one event type for an endpoint, oldest first.
     *
     * @return list<WebhookDelivery>
     */
    public function deliveriesOf(WebhookEndpoint $endpoint, ?string $type = null): array
    {
        return WebhookDelivery::query()
            ->where('webhook_endpoint_id', $endpoint->id)
            ->when($type !== null, fn ($query) => $query->where('event_type', $type))
            ->oldest()
            ->get()
            ->all();
    }
}
