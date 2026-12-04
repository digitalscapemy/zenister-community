<?php

namespace App\Billing;

use App\Actions\Billing\ChoosePlan;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Entitlements\PlanEnforcement;
use App\Enums\PlanStatus;
use App\Enums\SubscriptionStatus;
use App\Models\BillingCustomer;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\Team;
use Illuminate\Support\Arr;

/**
 * Everything the "Plan and billing" screen shows about one workspace.
 */
class Overview
{
    /** How many invoices the screen lists. */
    private const INVOICES_SHOWN = 24;

    public function __construct(
        private Subscriptions $subscriptions,
        private GatewayRegistry $gateways,
        private Coupons $coupons,
        private Entitlements $entitlements,
        private ChoosePlan $choosePlan,
        private Tax $tax,
        private PlanEnforcement $enforcement,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Team $team): array
    {
        $subscription = $this->subscriptions->current($team);
        $customer = BillingCustomer::for($team);
        $plans = $this->plans($team, $subscription);
        $currencies = array_values(array_unique(Arr::flatten(array_map(
            fn (array $plan): array => array_column($plan['prices'], 'currency'),
            $plans,
        ))));

        $gateways = [];

        foreach ($currencies as $currency) {
            $gateways[$currency] = array_map(fn ($gateway): array => [
                'key' => $gateway->key(),
                'label' => $gateway->label(),
                'description' => $gateway->description(),
            ], $this->gateways->for($currency));
        }

        return [
            'subscription' => $this->subscription($team, $subscription),
            'usage' => $this->entitlements->for($team)->summary(),
            // What the workspace has more of than its plan includes, and what was paused for it.
            'overPlan' => $this->enforcement->standing($team),
            'plans' => $plans,
            'currencies' => $currencies,
            // The currency the workspace already pays in, else the first one that can be paid.
            'currency' => $subscription?->price->currency
                ?? Arr::first($currencies, fn (string $currency): bool => $gateways[$currency] !== [])
                ?? ($currencies[0] ?? 'MYR'),
            'gateways' => $gateways,
            'paymentMethod' => $customer->paymentMethod(),
            'details' => Arr::only($customer->attributesToArray(), BillingCustomer::DETAILS),
            'invoices' => $this->invoices($team),
            'tax' => ['label' => $this->tax->label(), 'rate' => Money::basisPointsToPercent($this->tax->rate())],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function subscription(Team $team, ?Subscription $subscription): array
    {
        $plan = $subscription->plan ?? $this->entitlements->defaultPlan();
        $price = $subscription?->price;
        $paid = $subscription !== null && $subscription->isPaid();
        $coupon = $subscription === null ? null : $this->coupons->activeFor($subscription);
        $open = $subscription !== null && $subscription->status === SubscriptionStatus::PastDue ? $this->subscriptions->openInvoice($subscription) : null;
        $gateway = $paid && $this->gateways->has($subscription->gateway) ? $this->gateways->get($subscription->gateway) : null;

        $state = match (true) {
            $subscription === null => 'free',
            $subscription->status === SubscriptionStatus::Trialing => 'trialing',
            $subscription->status === SubscriptionStatus::PastDue => 'past_due',
            $subscription->cancel_at_period_end => 'canceling',
            $paid => 'active',
            // A plan given by an admin for a while.
            ! $plan?->is_default => 'comped',
            default => 'free',
        };

        return [
            'state' => $state,
            'plan' => $plan === null ? null : ['id' => $plan->id, 'key' => $plan->key, 'name' => $plan->name, 'tier' => $plan->tier],
            'is_paid' => $paid,
            'price_id' => $price?->id,
            'interval' => $price?->interval,
            'currency' => $price?->currency,
            'amount_minor' => $price?->amount_minor,
            'gateway' => $paid ? $subscription->gateway : null,
            'gateway_label' => $gateway?->label(),
            // Stripe has its own page for cards and invoices; CHIP does not.
            'has_portal' => $gateway !== null && $gateway->drivesRenewals(),
            'trial_ends_at' => $subscription?->trial_ends_at?->toIso8601String(),
            'current_period_end' => $subscription?->current_period_end?->toIso8601String(),
            'grace_ends_at' => $subscription?->grace_ends_at?->toIso8601String(),
            'next_retry_at' => $subscription?->next_dunning_at?->toIso8601String(),
            'pending' => $subscription?->pendingPrice === null ? null : [
                'plan' => $subscription->pendingPrice->plan->name,
                'interval' => $subscription->pendingPrice->interval,
                'amount_minor' => $subscription->pendingPrice->amount_minor,
                'currency' => $subscription->pendingPrice->currency,
            ],
            'coupon' => $coupon === null ? null : [
                'code' => $coupon->code,
                'summary' => $coupon->describe(),
                'ends_at' => $subscription->coupon_ends_at?->toIso8601String(),
            ],
            'open_invoice' => $open === null ? null : $this->invoice($team, $open),
        ];
    }

    /**
     * The plans in the picker: public and active, plus the one the
     * workspace is on, each with its prices and what it includes.
     *
     * @return array<int, array<string, mixed>>
     */
    private function plans(Team $team, ?Subscription $subscription): array
    {
        $currentPlan = $subscription->plan_id ?? $this->entitlements->defaultPlan()?->id;

        return Plan::query()
            ->where(fn ($query) => $query
                ->where(fn ($offered) => $offered->where('status', PlanStatus::Active->value)->where('is_public', true))
                ->orWhere('id', $currentPlan))
            ->with(['prices' => fn ($query) => $query->where('status', 'active')->where('amount_minor', '>', 0)->orderBy('currency')->orderBy('interval')])
            ->orderBy('tier')
            ->orderBy('sort')
            ->get()
            ->map(function (Plan $plan) use ($team, $currentPlan): array {
                $limits = [];

                foreach (Limit::cases() as $limit) {
                    // A stored null is "unlimited"; a missing key is "none".
                    $value = array_key_exists($limit->value, $plan->entitlements) ? $plan->entitlements[$limit->value] : 0;
                    $limits[$limit->apiName()] = $value === null ? null : max(0, (int) $value) * $limit->unitMultiplier();
                }

                $features = [];

                foreach (Feature::cases() as $feature) {
                    $features[$feature->apiName()] = ($plan->entitlements[$feature->value] ?? false) === true;
                }

                $first = $plan->prices->first();

                return [
                    'id' => $plan->id,
                    'key' => $plan->key,
                    'name' => $plan->name,
                    'description' => $plan->description,
                    'tier' => $plan->tier,
                    'is_default' => $plan->is_default,
                    'is_current' => $plan->id === $currentPlan,
                    // Only still listed because the workspace is on it.
                    'is_offered' => $plan->status === PlanStatus::Active && $plan->is_public,
                    'trial_days' => $first instanceof PlanPrice ? $this->choosePlan->trialDays($team, $first->setRelation('plan', $plan)) : null,
                    'limits' => $limits,
                    'features' => $features,
                    'prices' => $plan->prices->map(fn (PlanPrice $price): array => [
                        'id' => $price->id,
                        'currency' => $price->currency,
                        'interval' => $price->interval,
                        'amount_minor' => $price->amount_minor,
                        'tax_inclusive' => $price->tax_inclusive,
                    ])->values()->all(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function invoices(Team $team): array
    {
        return Invoice::query()
            ->where('team_id', $team->id)
            ->whereNotNull('number')
            ->orderByDesc('issued_at')
            ->orderByDesc('number')
            ->limit(self::INVOICES_SHOWN)
            ->get()
            ->map(fn (Invoice $invoice): array => $this->invoice($team, $invoice))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function invoice(Team $team, Invoice $invoice): array
    {
        $url = route('billing.invoices.show', ['team' => $team->slug, 'invoice' => $invoice->id]);

        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'issued_at' => $invoice->issued_at?->toIso8601String(),
            'currency' => $invoice->currency,
            'total_minor' => $invoice->total_minor,
            'tax_minor' => $invoice->tax_minor,
            'status' => $invoice->status->value,
            'status_label' => $invoice->status->label(),
            'url' => $url,
            // The same page with the print window open: "Save as PDF" there gives the file.
            'pdf_url' => $url.'?print=1',
            'hosted_url' => $invoice->hosted_url,
        ];
    }
}
