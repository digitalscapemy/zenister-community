<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One trip to a gateway's hosted page. The gateway tells us how it ended
 * (webhook, or asked on the way back); the redirect alone proves nothing.
 *
 * @property string $id
 * @property int $team_id
 * @property int|null $user_id
 * @property string $gateway
 * @property string $kind
 * @property string $status
 * @property string|null $plan_price_id
 * @property string|null $coupon_id
 * @property string|null $invoice_id
 * @property string|null $gateway_reference
 * @property int $amount_minor
 * @property string $currency
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 * @property-read PlanPrice|null $price
 * @property-read Invoice|null $invoice
 * @property-read Coupon|null $coupon
 */
#[Fillable([
    'team_id', 'user_id', 'gateway', 'kind', 'status', 'plan_price_id', 'coupon_id', 'invoice_id',
    'gateway_reference', 'amount_minor', 'currency', 'completed_at',
])]
class BillingCheckout extends Model
{
    use HasUuids;

    /** Start a subscription. */
    public const KIND_SUBSCRIBE = 'subscribe';

    /** Pay the difference of an upgrade. */
    public const KIND_CHANGE = 'change';

    /** Pay an invoice that is open. */
    public const KIND_INVOICE = 'invoice';

    /** Save a new payment method, with nothing to pay. */
    public const KIND_PAYMENT_METHOD = 'payment_method';

    public const PENDING = 'pending';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const CANCELED = 'canceled';

    public const EXPIRED = 'expired';

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<PlanPrice, $this>
     */
    public function price(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'plan_price_id');
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'completed_at' => 'datetime',
        ];
    }
}
