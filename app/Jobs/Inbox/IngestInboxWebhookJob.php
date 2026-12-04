<?php

namespace App\Jobs\Inbox;

use App\Actions\Inbox\HandleInboxWebhook;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Read one verified platform webhook into the inbox. Storing is idempotent,
 * so the job may be retried, and a platform may deliver the same event twice.
 */
class IngestInboxWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public int $timeout = 60;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public string $platform, public array $payload) {}

    public function handle(HandleInboxWebhook $webhook): void
    {
        $webhook->handle($this->platform, $this->payload);
    }
}
