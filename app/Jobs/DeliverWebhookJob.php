<?php

namespace App\Jobs;

use App\Webhooks\DeliveryPolicy;
use App\Webhooks\WebhookSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Make one attempt at one webhook delivery. All the rules live in
 * WebhookSender.
 *
 * The queue is only a hint that a delivery is due. The truth is the
 * delivery's row (`next_attempt_at`): a job that is lost is made up for by
 * `webhooks:work`, and a job that arrives twice or early does nothing. So
 * the job is never retried by the queue itself.
 */
class DeliverWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Above the 10 seconds an endpoint gets, below the queue's retry_after (90). */
    public int $timeout = 30;

    public function __construct(public string $deliveryId)
    {
        $this->onQueue(DeliveryPolicy::queue());
    }

    public function handle(WebhookSender $sender): void
    {
        $sender->attempt($this->deliveryId);
    }
}
