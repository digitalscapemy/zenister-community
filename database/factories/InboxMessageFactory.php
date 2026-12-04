<?php

namespace Database\Factories;

use App\Models\InboxMessage;
use App\Models\InboxThread;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InboxMessage>
 */
class InboxMessageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'thread_id' => InboxThread::factory(),
            'team_id' => fn (array $attributes) => InboxThread::query()->whereKey($attributes['thread_id'])->value('team_id'),
            'channel_id' => fn (array $attributes) => InboxThread::query()->whereKey($attributes['thread_id'])->value('channel_id'),
            'external_id' => 'message-'.fake()->unique()->numerify('########'),
            'direction' => InboxMessage::IN,
            'from_self' => false,
            'author' => ['id' => 'person-1', 'name' => 'Ada', 'handle' => null, 'avatar_url' => null, 'profile_url' => null],
            'body' => 'Hello there',
            'sent_at' => now(),
        ];
    }

    public function in(InboxThread $thread): static
    {
        return $this->state(fn () => ['thread_id' => $thread->id, 'team_id' => $thread->team_id, 'channel_id' => $thread->channel_id]);
    }

    public function outbound(string $status = InboxMessage::SENT): static
    {
        return $this->state(fn () => ['direction' => InboxMessage::OUT, 'from_self' => true, 'author' => null, 'delivery_status' => $status]);
    }
}
