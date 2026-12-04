<?php

namespace App\Enums;

/**
 * Where one event for one endpoint stands.
 */
enum WebhookDeliveryStatus: string
{
    /** Waiting for its first attempt, or for the next one after a failure. */
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    /** Over without success and without more attempts: a test, a `410 Gone`, or an endpoint that was switched off. */
    case Failed = 'failed';
    /** Every attempt of the retry schedule failed. */
    case Exhausted = 'exhausted';

    public function isOver(): bool
    {
        return $this !== self::Pending;
    }
}
