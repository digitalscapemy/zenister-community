<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One attempt to take money, and what was later refunded from it.
 * `(gateway, gateway_payment_id)` is unique: whatever a gateway repeats
 * about a payment lands on the same row.
 *
 * @property string $id
 * @property int|null $team_id
 * @property string|null $invoice_id
 * @property string $gateway
 * @property string $gateway_payment_id
 * @property string|null $method
 * @property PaymentStatus $status
 * @property int $amount_minor
 * @property int $refunded_minor
 * @property string $currency
 * @property string|null $failure_code
 * @property string|null $failure_message
 * @property Carbon|null $paid_at
 * @property array<string, mixed>|null $raw
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team|null $team
 * @property-read Invoice|null $invoice
 */
#[Fillable([
    'team_id', 'invoice_id', 'gateway', 'gateway_payment_id', 'method', 'status', 'amount_minor', 'refunded_minor',
    'currency', 'failure_code', 'failure_message', 'paid_at', 'raw',
])]
class Payment extends Model
{
    use HasUuids;

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * How much can still be refunded.
     */
    public function refundableMinor(): int
    {
        return $this->status->wasPaid() ? max(0, $this->amount_minor - $this->refunded_minor) : 0;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount_minor' => 'integer',
            'refunded_minor' => 'integer',
            'paid_at' => 'datetime',
            'raw' => 'array',
        ];
    }
}
