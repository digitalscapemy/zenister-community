<?php

namespace App\Billing;

use App\Billing\Data\Quote;
use App\Enums\InvoiceStatus;
use App\Models\BillingCustomer;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\Team;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Writes invoices: from a quote Zenister worked out, or as a copy of one a
 * gateway issued. Numbers are given once, in order, when an invoice is
 * issued; a draft has none.
 */
class Invoicing
{
    public function __construct(private Tax $tax) {}

    /**
     * Write a draft invoice from a quote.
     *
     * @param  array<string, mixed>  $attributes  period_start, period_end, plan_price_id, note, ...
     */
    public function draft(Team $team, ?Subscription $subscription, Quote $quote, string $kind, string $gateway, array $attributes = []): Invoice
    {
        return Invoice::query()->create([
            'team_id' => $team->id,
            'subscription_id' => $subscription?->id,
            'kind' => $kind,
            'status' => InvoiceStatus::Draft,
            'currency' => $quote->currency,
            'subtotal_minor' => $quote->subtotal,
            'discount_minor' => $quote->discount,
            'tax_minor' => $quote->tax,
            'total_minor' => $quote->total,
            'tax_rate' => Money::basisPointsToPercent($quote->taxRate),
            'tax_inclusive' => $quote->taxInclusive,
            'lines' => $quote->lines,
            'coupon_id' => $quote->coupon?->id,
            'gateway' => $gateway,
            ...$attributes,
        ]);
    }

    /**
     * Issue a draft: give it its number and freeze who it is from and to.
     */
    public function issue(Invoice $invoice, ?DateTimeInterface $at = null): Invoice
    {
        if ($invoice->number !== null) {
            return $invoice;
        }

        $at = CarbonImmutable::instance($at ?? now());

        return DB::transaction(function () use ($invoice, $at): Invoice {
            $invoice->forceFill([
                'number' => $this->nextNumber($at),
                'status' => $invoice->status === InvoiceStatus::Draft ? InvoiceStatus::Open : $invoice->status,
                'issued_at' => $invoice->issued_at ?? $at,
                'due_at' => $invoice->due_at ?? $at,
                'billing_snapshot' => $invoice->billing_snapshot ?? $this->snapshot($invoice->team),
            ])->save();

            return $invoice;
        });
    }

    /**
     * Mark an invoice paid. Returns false when it already was, so whatever
     * follows a payment happens once.
     */
    public function markPaid(Invoice $invoice, ?DateTimeInterface $at = null): bool
    {
        return DB::transaction(function () use ($invoice, $at): bool {
            $fresh = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->first();

            if ($fresh === null || $fresh->isPaid()) {
                return false;
            }

            $this->issue($fresh, $at);
            $fresh->forceFill(['status' => InvoiceStatus::Paid, 'paid_at' => $at ?? now()])->save();
            $invoice->setRawAttributes($fresh->getAttributes(), true);

            return true;
        });
    }

    /**
     * Close an invoice that will not be paid. A draft is void; an issued
     * invoice keeps its number and is marked void, or uncollectible when
     * payment was tried and given up on.
     */
    public function close(Invoice $invoice, bool $uncollectible = false): void
    {
        if ($invoice->isPaid() || in_array($invoice->status, [InvoiceStatus::Void, InvoiceStatus::Uncollectible], true)) {
            return;
        }

        $invoice->forceFill([
            'status' => $uncollectible && $invoice->number !== null ? InvoiceStatus::Uncollectible : InvoiceStatus::Void,
        ])->save();
    }

    /**
     * Keep a copy of an invoice a gateway issued itself (Stripe), under a
     * Zenister number. The same gateway invoice always lands on the same row.
     *
     * @param  array<string, mixed>  $data  The `invoice` part of a GatewayEvent.
     */
    public function mirror(Team $team, ?Subscription $subscription, string $gateway, string $currency, array $data, ?DateTimeInterface $at = null): Invoice
    {
        $invoice = Invoice::query()->firstOrNew(['gateway' => $gateway, 'gateway_invoice_id' => (string) $data['id']]);

        $invoice->forceFill([
            'team_id' => $team->id,
            'subscription_id' => $subscription->id ?? $invoice->subscription_id,
            'kind' => match ($data['reason'] ?? '') {
                'subscription_create' => Invoice::KIND_SUBSCRIPTION,
                'subscription_cycle' => Invoice::KIND_RENEWAL,
                'subscription_update' => Invoice::KIND_PRORATION,
                default => Invoice::KIND_MANUAL,
            },
            'currency' => strtoupper($currency),
            'subtotal_minor' => (int) ($data['subtotal_minor'] ?? 0),
            'discount_minor' => (int) ($data['discount_minor'] ?? 0),
            'tax_minor' => (int) ($data['tax_minor'] ?? 0),
            'total_minor' => (int) ($data['total_minor'] ?? 0),
            'tax_rate' => (string) ($data['tax_rate'] ?? '0'),
            'lines' => array_values((array) ($data['lines'] ?? [])),
            'hosted_url' => $data['hosted_url'] ?? $invoice->hosted_url,
            'period_start' => self::time($data['period_start'] ?? null) ?? $invoice->period_start,
            'period_end' => self::time($data['period_end'] ?? null) ?? $invoice->period_end,
            'plan_price_id' => $invoice->plan_price_id ?? $subscription?->plan_price_id,
        ]);

        if (! $invoice->exists) {
            $invoice->status = InvoiceStatus::Draft;
        }

        $invoice->save();

        return $this->issue($invoice, $at);
    }

    /**
     * The next invoice number, e.g. ZN-2026-000123. One counter per year,
     * locked while it is read and raised: no number is given twice.
     */
    public function nextNumber(DateTimeInterface $at): string
    {
        $year = $at->format('Y');
        $key = "invoice.{$year}";

        $next = DB::transaction(function () use ($key): int {
            DB::table('billing_sequences')->insertOrIgnore(['key' => $key, 'value' => 0, 'created_at' => now(), 'updated_at' => now()]);

            $current = (int) DB::table('billing_sequences')->where('key', $key)->lockForUpdate()->value('value');

            DB::table('billing_sequences')->where('key', $key)->update(['value' => $current + 1, 'updated_at' => now()]);

            return $current + 1;
        });

        return sprintf('%s-%s-%06d', (string) config('billing.invoice.prefix', 'ZN'), $year, $next);
    }

    /**
     * Seller and buyer as they are right now, to freeze on an invoice.
     *
     * @return array<string, mixed>
     */
    public function snapshot(?Team $team): array
    {
        return [
            'seller' => $this->seller(),
            'buyer' => $team === null ? [] : BillingCustomer::for($team)->snapshot(),
            'tax_label' => $this->tax->label(),
        ];
    }

    /**
     * The business details an admin entered for invoices.
     *
     * @return array<string, string|null>
     */
    public function seller(): array
    {
        return [
            'name' => (string) (config('billing.business.name') ?: config('app.name')),
            'registration_no' => config('billing.business.registration_no'),
            'tax_no' => config('billing.business.tax_no'),
            'address' => config('billing.business.address'),
            'email' => config('billing.business.email'),
        ];
    }

    private static function time(mixed $unix): ?CarbonImmutable
    {
        return is_numeric($unix) ? CarbonImmutable::createFromTimestamp((int) $unix) : null;
    }
}
