<?php

namespace Database\Factories;

use App\Connectors\Inbox\InboxKind;
use App\Inbox\ThreadStatus;
use App\Models\Channel;
use App\Models\InboxThread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InboxThread>
 */
class InboxThreadFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->name();

        return [
            'channel_id' => Channel::factory(),
            'team_id' => fn (array $attributes) => Channel::query()->whereKey($attributes['channel_id'])->value('team_id'),
            'platform' => fn (array $attributes) => Channel::query()->whereKey($attributes['channel_id'])->value('platform'),
            'kind' => InboxKind::Comment,
            'external_thread_id' => 'thread-'.fake()->unique()->numerify('########'),
            'participant' => ['id' => 'person-'.fake()->unique()->numerify('######'), 'name' => $name, 'handle' => null, 'avatar_url' => null, 'profile_url' => null],
            'participant_search' => mb_strtolower($name),
            'status' => ThreadStatus::Open,
            'unread_count' => 1,
            'message_count' => 1,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
            'last_message_preview' => 'Hello there',
        ];
    }

    public function on(Channel $channel): static
    {
        return $this->state(fn () => ['channel_id' => $channel->id, 'team_id' => $channel->team_id, 'platform' => $channel->platform]);
    }

    public function kind(InboxKind $kind): static
    {
        return $this->state(fn () => ['kind' => $kind]);
    }

    public function done(): static
    {
        return $this->state(fn () => ['status' => ThreadStatus::Done, 'unread_count' => 0]);
    }
}
