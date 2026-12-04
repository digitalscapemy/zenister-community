<?php

namespace App\Billing;

use App\Billing\Data\GatewayEvent;
use App\Billing\Exceptions\BillingException;
use App\Models\BillingEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The door every gateway webhook comes through: the event is stored first,
 * then applied once.
 *
 * `(gateway, event id)` is unique. An event seen before and dealt with is
 * acknowledged and not applied again; one that failed is tried again when
 * the gateway repeats it, or when an admin asks for it in /admin (Gateway
 * events). Order is the business of Subscriptions::handle(), which ignores
 * news older than what it already knows.
 */
class GatewayEvents
{
    public function __construct(private Subscriptions $subscriptions) {}

    /**
     * Store and apply an event whose signature has been verified.
     *
     * @throws Throwable when applying it failed; the event stays stored as failed.
     */
    public function receive(GatewayEvent $event): BillingEvent
    {
        $stored = $this->store($event);

        if ($stored->isDone()) {
            return $stored;
        }

        if ($event->kind === GatewayEvent::IGNORED) {
            $stored->forceFill(['status' => BillingEvent::IGNORED, 'processed_at' => now()])->save();

            return $stored;
        }

        return $this->apply($stored, $event);
    }

    /**
     * Whether an admin may run a stored event again: it is one billing acts
     * on, and it has not been applied.
     */
    public function canReprocess(BillingEvent $stored): bool
    {
        return $stored->status !== BillingEvent::PROCESSED && $stored->kind !== GatewayEvent::IGNORED;
    }

    /**
     * Apply a stored event again, from what was kept of it. For an event
     * that failed (a bug since fixed, the gateway unreachable) or that was
     * skipped because what it belongs to arrived later.
     *
     * The log never holds the token of a saved card or anything about the
     * card, so a run from the log records the payment, the invoice and the
     * subscription, but cannot save a payment method.
     *
     * @throws BillingException when the event is not one that can be run again.
     * @throws Throwable when applying it failed again; the event stays stored as failed.
     */
    public function reprocess(BillingEvent $stored): BillingEvent
    {
        if (! $this->canReprocess($stored)) {
            throw new BillingException($stored->status === BillingEvent::PROCESSED
                ? 'This event has been applied already.'
                : 'Billing does not act on this kind of event.');
        }

        $data = $stored->payload['data'] ?? [];
        $object = $stored->payload['object'] ?? [];

        return $this->apply($stored, new GatewayEvent(
            $stored->gateway,
            $stored->event_id,
            $stored->type,
            $stored->kind,
            ($stored->occurred_at ?? $stored->created_at ?? now())->getTimestamp(),
            is_array($data) ? $data : [],
            is_array($object) ? $object : [],
        ), again: true);
    }

    /**
     * Apply an event and write down how it went. `$again` also takes an
     * event that was looked at before and skipped.
     *
     * @throws Throwable
     */
    private function apply(BillingEvent $stored, GatewayEvent $event, bool $again = false): BillingEvent
    {
        try {
            return DB::transaction(function () use ($stored, $event, $again): BillingEvent {
                // Two deliveries of one event at the same moment: the second waits here.
                $locked = BillingEvent::query()->whereKey($stored->id)->lockForUpdate()->firstOrFail();

                if ($again ? $locked->status === BillingEvent::PROCESSED : $locked->isDone()) {
                    return $locked;
                }

                $acted = $this->subscriptions->handle($event);

                $locked->forceFill([
                    'status' => $acted ? BillingEvent::PROCESSED : BillingEvent::IGNORED,
                    'attempts' => $locked->attempts + 1,
                    'error' => null,
                    'processed_at' => now(),
                ])->save();

                return $locked;
            });
        } catch (Throwable $e) {
            // Written outside the transaction that was just rolled back.
            BillingEvent::query()->whereKey($stored->id)->update([
                'status' => BillingEvent::FAILED,
                'attempts' => DB::raw('attempts + 1'),
                'error' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 1000),
            ]);

            throw $e;
        }
    }

    private function store(GatewayEvent $event): BillingEvent
    {
        $key = ['gateway' => $event->gateway, 'event_id' => $event->id];

        try {
            return BillingEvent::query()->firstOrCreate($key, [
                'type' => $event->type,
                'kind' => $event->kind,
                'status' => BillingEvent::RECEIVED,
                'occurred_at' => CarbonImmutable::createFromTimestamp($event->occurredAt),
                // Neither the token a saved card is charged with nor anything about the card is written to the log.
                'payload' => ['data' => array_diff_key($event->data, ['token' => true, 'method' => true]), 'object' => $event->payload],
            ]);
        } catch (UniqueConstraintViolationException) {
            return BillingEvent::query()->where($key)->firstOrFail();
        }
    }
}
