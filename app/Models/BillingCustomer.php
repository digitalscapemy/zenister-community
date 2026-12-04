<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Who a workspace is to the billing system: the details printed on its
 * invoices, its identity at each gateway, and a summary of the payment
 * method it saved. Never holds a card number.
 *
 * @property string $id
 * @property int $team_id
 * @property string|null $legal_name
 * @property string|null $email
 * @property string|null $address_line1
 * @property string|null $address_line2
 * @property string|null $city
 * @property string|null $state
 * @property string|null $postcode
 * @property string|null $country
 * @property string|null $tax_id
 * @property string|null $stripe_id
 * @property string|null $chip_client_id
 * @property string|null $chip_token
 * @property string|null $pm_gateway
 * @property string|null $pm_type
 * @property string|null $pm_brand
 * @property string|null $pm_last_four
 * @property string|null $pm_expires
 * @property Carbon|null $trial_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Team $team
 */
#[Fillable([
    'team_id', 'legal_name', 'email', 'address_line1', 'address_line2', 'city', 'state', 'postcode', 'country', 'tax_id',
    'stripe_id', 'chip_client_id', 'chip_token', 'pm_gateway', 'pm_type', 'pm_brand', 'pm_last_four', 'pm_expires', 'trial_used_at',
])]
#[Hidden(['chip_token'])]
class BillingCustomer extends Model
{
    use HasUuids;

    /** The fields a workspace owner edits under "Billing details". */
    public const DETAILS = ['legal_name', 'email', 'address_line1', 'address_line2', 'city', 'state', 'postcode', 'country', 'tax_id'];

    /**
     * The billing record of a team, created on first use.
     */
    public static function for(Team $team): self
    {
        return static::query()->firstOrCreate(['team_id' => $team->id]);
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class)->withTrashed();
    }

    /**
     * Whether a payment method is saved at the given gateway that can be
     * charged without the customer present.
     */
    public function hasPaymentMethod(string $gateway): bool
    {
        return match ($gateway) {
            'chip' => filled($this->chip_token),
            'stripe' => filled($this->stripe_id) && $this->pm_gateway === 'stripe',
            default => false,
        };
    }

    /**
     * The saved payment method as shown to the workspace, or null.
     *
     * @return array{gateway: string, type: string|null, brand: string|null, last_four: string|null, expires: string|null}|null
     */
    public function paymentMethod(): ?array
    {
        if ($this->pm_gateway === null) {
            return null;
        }

        return [
            'gateway' => $this->pm_gateway,
            'type' => $this->pm_type,
            'brand' => $this->pm_brand,
            'last_four' => $this->pm_last_four,
            'expires' => $this->pm_expires,
        ];
    }

    /**
     * The buyer's details as an invoice records them.
     *
     * @return array<string, string|null>
     */
    public function snapshot(): array
    {
        return [
            'name' => $this->legal_name ?: $this->team->name,
            'email' => $this->email,
            'address_line1' => $this->address_line1,
            'address_line2' => $this->address_line2,
            'city' => $this->city,
            'state' => $this->state,
            'postcode' => $this->postcode,
            'country' => $this->country,
            'tax_id' => $this->tax_id,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'chip_token' => 'encrypted',
            'trial_used_at' => 'datetime',
        ];
    }
}
