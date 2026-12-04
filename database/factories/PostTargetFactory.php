<?php

namespace Database\Factories;

use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PostTarget>
 */
class PostTargetFactory extends Factory
{
    /**
     * Define the model's default state. Make it for a post and a channel:
     * `PostTarget::factory()->for($post)->for($channel)->create()`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'post_id' => Post::factory(),
            'channel_id' => Channel::factory(),
            'team_id' => fn (array $attributes) => Post::query()->withTrashed()->whereKey($attributes['post_id'])->value('team_id'),
            'platform' => fn (array $attributes) => Channel::query()->whereKey($attributes['channel_id'])->value('platform'),
        ];
    }
}
