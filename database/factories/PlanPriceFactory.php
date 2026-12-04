<?php

namespace Database\Factories;

use App\Models\Plan;
use App\Models\PlanPrice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlanPrice>
 */
class PlanPriceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'plan_id' => Plan::factory(),
            'currency' => 'MYR',
            'interval' => 'month',
            'amount_minor' => 4900,
            'tax_inclusive' => false,
            'stripe_price_id' => null,
            'status' => 'active',
        ];
    }
}
