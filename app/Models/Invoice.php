<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A numbered invoice. All amounts are minor units of `currency`.
 *
 * @property string $id
 * @property int|null $team_id
 * @property string|null $subscription_id
 * @property string|null $number
 * @property string $kind
 * @property InvoiceStatus $status
 * @property string $currency
 * @property int $subtotal_minor
 * @property int $discount_minor
 * @property int $tax_minor
 * @property int $total_minor
 * @property string $tax_rate
 * @property bool $tax_inclusive
 * @property list<array{description: string, amount_minor: int}> $lines
 * @property array<string, mixed>|null $billing_snapshot
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 * @property string $gateway
 * @property string|null $gateway_invoice_id
 * @property string|null $hosted_url
 * @property string|null $plan_price_id
 * @property string|null $coupon_id
 * @property string|null $note
 * @property Carbon|null $issued_at
 * @property Carbon|null $due_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team|null $team
 * @property-read Subscription|null $subscription
 * @property-read Collection<int, Payment> $payments
 */
#[Fillable([
    'team_id', 'subscription_id', 'number', 'kind', 'status', 'currency', 'subtotal_minor', 'discount_minor', 'tax_minor',
    'total_minor', 'tax_rate', 'tax_inclusive', 'lines', 'billing_snapshot', 'period_start', 'period_end', 'gateway',
    'gateway_invoice_id', 'hosted_url', 'plan_price_id', 'coupon_id', 'note', 'issued_at', 'due_at', 'paid_at',
])]
class Invoice extends Model
{
    use HasUuids;

    /** The first invoice of a subscription. */
    public const KIND_SUBSCRIPTION = 'subscription';

    public const KIND_RENEWAL = 'renewal';

    /** The difference charged when a plan is upgraded mid-period. */
    public const KIND_PRORATION = 'proration';

    public const KIND_MANUAL = 'manual';

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function isPaid(): bool
    {
        return in_array($this->status, [InvoiceStatus::Paid, InvoiceStatus::Refunded], true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'subtotal_minor' => 'integer',
            'discount_minor' => 'integer',
            'tax_minor' => 'integer',
            'total_minor' => 'integer',
            'tax_rate' => 'decimal:2',
            'tax_inclusive' => 'boolean',
            'lines' => 'array',
            'billing_snapshot' => 'array',
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'issued_at' => 'datetime',
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }
}
