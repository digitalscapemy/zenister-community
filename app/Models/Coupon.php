<?php

namespace App\Models;

use App\Billing\Money;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A discount code: a percentage or a fixed amount, for one invoice, a number
 * of months, or for as long as the subscription lasts.
 *
 * @property string $id
 * @property string $code
 * @property string $name
 * @property string|null $percent_off
 * @property int|null $amount_off_minor
 * @property string|null $currency
 * @property string $duration
 * @property int|null $duration_months
 * @property int|null $max_redemptions
 * @property int $times_redeemed
 * @property list<string>|null $plan_ids
 * @property Carbon|null $starts_at
 * @property Carbon|null $expires_at
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'code', 'name', 'percent_off', 'amount_off_minor', 'currency', 'duration', 'duration_months',
    'max_redemptions', 'times_redeemed', 'plan_ids', 'starts_at', 'expires_at', 'status',
])]
class Coupon extends Model
{
    use HasUuids;

    public const ONCE = 'once';

    public const REPEATING = 'repeating';

    public const FOREVER = 'forever';

    /**
     * Bootstrap the model and its traits.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::saving(function (Coupon $coupon) {
            $coupon->code = self::normalise($coupon->code);
            $coupon->currency = $coupon->currency === null ? null : strtoupper($coupon->currency);
        });
    }

    /**
     * Codes are compared in upper case, without surrounding spaces.
     */
    public static function normalise(string $code): string
    {
        return strtoupper(trim($code));
    }

    public static function findByCode(string $code): ?self
    {
        return static::query()->where('code', self::normalise($code))->first();
    }

    /**
     * @return HasMany<CouponRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class);
    }

    public function isPercent(): bool
    {
        return $this->percent_off !== null;
    }

    /**
     * The percentage in basis points: 12.50% is 1250.
     */
    public function percentBasisPoints(): int
    {
        return (int) round(((float) $this->percent_off) * 100);
    }

    /**
     * What the coupon takes off an amount, never more than the amount.
     */
    public function discountOn(int $amountMinor): int
    {
        if ($amountMinor <= 0) {
            return 0;
        }

        $discount = $this->isPercent()
            ? intdiv($amountMinor * $this->percentBasisPoints() + 5000, 10000)
            : (int) $this->amount_off_minor;

        return max(0, min($amountMinor, $discount));
    }

    /**
     * "20% off for 3 months", "RM 10.00 off once".
     */
    public function describe(): string
    {
        $what = $this->isPercent()
            ? rtrim(rtrim(number_format((float) $this->percent_off, 2), '0'), '.').'% off'
            : Money::format((int) $this->amount_off_minor, (string) $this->currency).' off';

        return $what.' '.match ($this->duration) {
            self::FOREVER => 'every invoice',
            self::REPEATING => 'for '.$this->duration_months.' '.($this->duration_months === 1 ? 'month' : 'months'),
            default => 'the first invoice',
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'percent_off' => 'decimal:2',
            'amount_off_minor' => 'integer',
            'duration_months' => 'integer',
            'max_redemptions' => 'integer',
            'times_redeemed' => 'integer',
            'plan_ids' => 'array',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }
}
