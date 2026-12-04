<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One workspace using one coupon. A workspace uses a coupon once.
 *
 * @property string $id
 * @property string $coupon_id
 * @property int $team_id
 * @property string|null $subscription_id
 * @property Carbon $redeemed_at
 */
#[Fillable(['coupon_id', 'team_id', 'subscription_id', 'redeemed_at'])]
class CouponRedemption extends Model
{
    use HasUuids;

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['redeemed_at' => 'datetime'];
    }
}
