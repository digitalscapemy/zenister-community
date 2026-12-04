<?php

namespace Database\Factories;

use App\Enums\WebhookEndpointStatus;
use App\Models\Team;
use App\Models\WebhookEndpoint;
use App\Webhooks\WebhookEventType;
use App\Webhooks\WebhookSignature;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WebhookEndpoint>
 */
class WebhookEndpointFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'url' => 'https://hooks.'.fake()->unique()->domainWord().'.org/zenister',
            'events' => [WebhookEventType::ALL],
        ];
    }

    public function configure(): static
    {
        // `secret` is not mass assignable, so it is set here.
        return $this->afterMaking(function (WebhookEndpoint $endpoint) {
            if (! isset($endpoint->getAttributes()['secret'])) {
                $endpoint->secret = WebhookSignature::newSecret();
            }
        });
    }

    /**
     * @param  list<string>  $events
     */
    public function events(array $events): static
    {
        return $this->state(fn () => ['events' => $events]);
    }

    public function paused(): static
    {
        return $this->afterMaking(fn (WebhookEndpoint $endpoint) => $endpoint->status = WebhookEndpointStatus::Paused);
    }

    public function disabled(string $reason = WebhookEndpoint::DISABLED_CONSECUTIVE_FAILURES): static
    {
        return $this->afterMaking(function (WebhookEndpoint $endpoint) use ($reason) {
            $endpoint->status = WebhookEndpointStatus::Disabled;
            $endpoint->disabled_reason = $reason;
        });
    }
}
