<?php

namespace App\Actions\Billing;

use App\Audit\Audit;
use App\Models\BillingCustomer;
use App\Models\Team;
use Illuminate\Support\Arr;

/**
 * Save who a workspace's invoices are made out to. Invoices already issued
 * keep the details they were issued with.
 */
class UpdateBillingDetails
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function handle(Team $team, array $details): BillingCustomer
    {
        $customer = BillingCustomer::for($team);
        $before = Arr::only($customer->attributesToArray(), BillingCustomer::DETAILS);

        $clean = [];

        foreach (BillingCustomer::DETAILS as $field) {
            $value = $details[$field] ?? null;
            $clean[$field] = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }

        if ($clean['country'] !== null) {
            $clean['country'] = strtoupper($clean['country']);
        }

        $customer->forceFill($clean)->save();

        $changes = Audit::diff($before, Arr::only($customer->attributesToArray(), BillingCustomer::DETAILS));

        if ($changes !== []) {
            // Field names only: an address is nobody's business in a log.
            Audit::record('billing.details.updated', $team, ['fields_changed' => $changes['fields_changed']], team: $team);
        }

        return $customer;
    }
}
