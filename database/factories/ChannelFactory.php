<?php

namespace Database\Factories;

use App\Enums\ChannelStatus;
use App\Models\Channel;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Channel>
 */
class ChannelFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $handle = fake()->unique()->userName();

        return [
            'team_id' => Team::factory(),
            'platform' => 'bluesky',
            'external_id' => 'did:plc:'.fake()->unique()->lexify('????????????????'),
            'kind' => 'profile',
            'name' => fake()->name(),
            'handle' => "@{$handle}.bsky.social",
            'status' => ChannelStatus::Active,
        ];
    }

    public function platform(string $platform): static
    {
        return $this->state(fn () => ['platform' => $platform]);
    }

    public function needsReconnect(string $reason = 'token_revoked'): static
    {
        return $this->state(fn () => [
            'status' => ChannelStatus::ReconnectRequired,
            'status_reason' => $reason,
        ]);
    }

    public function paused(): static
    {
        return $this->state(fn () => ['status' => ChannelStatus::Paused]);
    }

    public function disconnected(): static
    {
        return $this->state(fn () => [
            'status' => ChannelStatus::Disconnected,
            'disconnected_at' => now(),
        ]);
    }
}
