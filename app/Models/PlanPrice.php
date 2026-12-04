<?php

namespace App\Models;

use Database\Factories\PlanPriceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A price for a plan, per currency and billing interval. Old prices are
 * archived rather than changed, so existing subscriptions keep pointing at
 * the row they were sold on.
 *
 * @property string $id
 * @property string $plan_id
 * @property string $currency
 * @property string $interval
 * @property int $amount_minor
 * @property bool $tax_inclusive
 * @property string|null $stripe_price_id
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Plan $plan
 */
#[Fillable(['plan_id', 'currency', 'interval', 'amount_minor', 'tax_inclusive', 'stripe_price_id', 'status'])]
class PlanPrice extends Model
{
    /** @use HasFactory<PlanPriceFactory> */
    use HasFactory, HasUuids;

    /**
     * Get the plan this price belongs to.
     *
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'tax_inclusive' => 'boolean',
        ];
    }
}
