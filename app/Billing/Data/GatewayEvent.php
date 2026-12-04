<?php

namespace App\Billing\Data;

/**
 * Something a gateway told us, in one shape for every gateway. Built by a
 * gateway from a verified webhook or from an API answer; applied by
 * App\Billing\Subscriptions.
 *
 * `data` by kind (a key that does not apply is absent or null):
 *
 * PAYMENT_SUCCEEDED / PAYMENT_FAILED
 *   payment_id      string       the gateway's id for the payment (dedupe key)
 *   amount_minor    int
 *   currency        string
 *   paid_at         int|null     unix time
 *   checkout_ref    string|null  hosted page the payment came from
 *   subscription_ref string|null gateway subscription the payment belongs to
 *   customer_ref    string|null
 *   method          array|null   {type, brand, last_four, expires}
 *   token           string|null  reusable token for later charges (CHIP)
 *   invoice         array|null   the gateway's own invoice, to mirror:
 *                                {id, reason, subtotal_minor, discount_minor, tax_minor, total_minor,
 *                                 tax_rate, hosted_url, period_start, period_end, lines}
 *   refs            array        other ids for the same payment (charge, payment_intent)
 *   failure_code, failure_message  string|null   (PAYMENT_FAILED)
 *
 * SUBSCRIPTION_SYNCED / SUBSCRIPTION_ENDED   (gateways that run subscriptions themselves)
 *   subscription_ref, customer_ref, status ("active" | "past_due" | "incomplete"),
 *   price_ref, team_id, plan_price_id, checkout_id, period_start, period_end,
 *   cancel_at_period_end, schedule_ref, method
 *
 * CHECKOUT_COMPLETED
 *   checkout_ref, subscription_ref, customer_ref
 *
 * METHOD_SAVED
 *   checkout_ref, token, method
 *
 * REFUNDED
 *   payment_ids     list<string> ids the payment may be known by
 *   refunded_minor  int          total refunded so far
 */
final readonly class GatewayEvent
{
    public const PAYMENT_SUCCEEDED = 'payment_succeeded';

    public const PAYMENT_FAILED = 'payment_failed';

    public const SUBSCRIPTION_SYNCED = 'subscription_synced';

    public const SUBSCRIPTION_ENDED = 'subscription_ended';

    public const CHECKOUT_COMPLETED = 'checkout_completed';

    public const METHOD_SAVED = 'method_saved';

    public const REFUNDED = 'refunded';

    /** Verified, but nothing billing acts on. */
    public const IGNORED = 'ignored';

    /**
     * @param  string  $id  The gateway's id for this event; a repeat carries the same one.
     * @param  string  $type  The gateway's own name for it, for the log.
     * @param  int  $occurredAt  Unix time the gateway says it happened.
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $payload  What is stored for the admin log. Never secrets or card numbers.
     */
    public function __construct(
        public string $gateway,
        public string $id,
        public string $type,
        public string $kind,
        public int $occurredAt,
        public array $data = [],
        public array $payload = [],
    ) {}

    public function string(string $key): ?string
    {
        $value = $this->data[$key] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    public function int(string $key): ?int
    {
        $value = $this->data[$key] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }
}
