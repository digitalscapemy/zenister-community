<?php

namespace Database\Factories;

use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Enums\PlanStatus;
use App\Models\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Plan>
 */
class PlanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->lexify('Plan ?????');

        return [
            'key' => Str::slug($name),
            'name' => $name,
            'description' => null,
            'tier' => 1,
            'status' => PlanStatus::Active,
            'is_public' => true,
            'is_default' => false,
            'trial_days' => 0,
            'entitlements' => [
                Limit::Channels->value => 10,
                Limit::Members->value => 3,
                Limit::PostsMonthly->value => 1000,
                Limit::MediaStorage->value => 20,
                Limit::ActiveFlows->value => 10,
                Limit::ApiCallsMonthly->value => 10000,
                Feature::Inbox->value => true,
                Feature::Insights->value => true,
                Feature::Api->value => true,
                Feature::Mcp->value => true,
                'connectors.allowed' => '*',
            ],
            'sort' => 0,
        ];
    }

    /**
     * Indicate that new teams are put on this plan.
     */
    public function default(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_default' => true,
        ]);
    }

    /**
     * Replace or add entitlement values on top of the defaults.
     *
     * @param  array<string, mixed>  $entitlements
     */
    public function withEntitlements(array $entitlements): static
    {
        return $this->state(fn (array $attributes) => [
            'entitlements' => [...$attributes['entitlements'], ...$entitlements],
        ]);
    }
}
