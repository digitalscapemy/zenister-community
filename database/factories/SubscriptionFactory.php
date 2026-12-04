<?php

namespace Database\Factories;

use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subscription>
 */
class SubscriptionFactory extends Factory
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
            'plan_id' => Plan::factory(),
            'plan_price_id' => null,
            'gateway' => 'manual',
            'gateway_subscription_id' => null,
            'status' => SubscriptionStatus::Active,
            'current_period_start' => now(),
            'current_period_end' => null,
            'cancel_at_period_end' => false,
        ];
    }

    /**
     * Indicate that the subscription has been canceled.
     */
    public function canceled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => SubscriptionStatus::Canceled,
            'canceled_at' => now(),
            'ended_at' => now(),
        ]);
    }
}
