<?php

namespace App\Models;

use App\Entitlements\Entitlements;
use App\Enums\SubscriptionStatus;
use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Which plan a team is on. Gateway-neutral: payment providers update this
 * row, and entitlements only ever read this row.
 *
 * @property string $id
 * @property int $team_id
 * @property string $plan_id
 * @property string|null $plan_price_id
 * @property string $gateway
 * @property string|null $gateway_subscription_id
 * @property SubscriptionStatus $status
 * @property Carbon|null $trial_ends_at
 * @property Carbon|null $current_period_start
 * @property Carbon|null $current_period_end
 * @property bool $cancel_at_period_end
 * @property Carbon|null $canceled_at
 * @property Carbon|null $ended_at
 * @property Carbon|null $grace_ends_at
 * @property int $dunning_step
 * @property Carbon|null $past_due_since
 * @property Carbon|null $next_dunning_at
 * @property string|null $pending_plan_price_id
 * @property string|null $coupon_id
 * @property Carbon|null $coupon_ends_at
 * @property string|null $cancel_reason
 * @property Carbon|null $trial_reminded_at
 * @property Carbon|null $gateway_synced_at
 * @property array<string, mixed>|null $meta
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 * @property-read Plan $plan
 * @property-read PlanPrice|null $price
 * @property-read PlanPrice|null $pendingPrice
 * @property-read Coupon|null $coupon
 */
#[Fillable([
    'team_id',
    'plan_id',
    'plan_price_id',
    'gateway',
    'gateway_subscription_id',
    'status',
    'trial_ends_at',
    'current_period_start',
    'current_period_end',
    'cancel_at_period_end',
    'canceled_at',
    'ended_at',
    'grace_ends_at',
    'dunning_step',
    'past_due_since',
    'next_dunning_at',
    'pending_plan_price_id',
    'coupon_id',
    'coupon_ends_at',
    'cancel_reason',
    'trial_reminded_at',
    'gateway_synced_at',
    'meta',
])]
class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory, HasUuids;

    /**
     * Bootstrap the model and its traits.
     */
    protected static function boot(): void
    {
        parent::boot();

        $forget = fn (Subscription $subscription) => app(Entitlements::class)->forget($subscription->team_id);

        static::saved($forget);
        static::deleted($forget);
    }

    /**
     * Get the team this subscription belongs to.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        // A deleted workspace still has its subscription, until billing ends it.
        return $this->belongsTo(Team::class)->withTrashed();
    }

    /**
     * Get the plan the team is subscribed to.
     *
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * Get the price the team is paying, if any.
     *
     * @return BelongsTo<PlanPrice, $this>
     */
    public function price(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'plan_price_id');
    }

    /**
     * Get the price a downgrade moves to at the end of the period, if one is waiting.
     *
     * @return BelongsTo<PlanPrice, $this>
     */
    public function pendingPrice(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'pending_plan_price_id');
    }

    /**
     * Get the coupon discounting this subscription, if any.
     *
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /**
     * Get the invoices issued for this subscription.
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * Whether a gateway bills this subscription. False for plans given by
     * hand: the default plan, a comped plan, a trial not paid for yet.
     */
    public function isPaid(): bool
    {
        return $this->gateway !== 'manual';
    }

    /**
     * Scope to subscriptions that have not ended.
     *
     * @param  Builder<Subscription>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->whereNotIn('status', array_column(SubscriptionStatus::ended(), 'value'));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'trial_ends_at' => 'datetime',
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'cancel_at_period_end' => 'boolean',
            'canceled_at' => 'datetime',
            'ended_at' => 'datetime',
            'grace_ends_at' => 'datetime',
            'dunning_step' => 'integer',
            'past_due_since' => 'datetime',
            'next_dunning_at' => 'datetime',
            'coupon_ends_at' => 'datetime',
            'trial_reminded_at' => 'datetime',
            'gateway_synced_at' => 'datetime',
            'meta' => 'array',
        ];
    }
}
