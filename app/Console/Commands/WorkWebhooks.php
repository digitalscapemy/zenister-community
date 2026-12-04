<?php

namespace App\Console\Commands;

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Webhooks\DeliveryPolicy;
use App\Webhooks\WebhookSender;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('webhooks:work')]
#[Description('Queue webhook deliveries that are due, switch off endpoints that kept failing, and delete old deliveries')]
class WorkWebhooks extends Command
{
    /**
     * Runs every minute (routes/console.php). The safety net under the
     * queue: a retry whose job was lost (a flushed Redis, a restart) is
     * queued again from its row. Safe to run at the same moment as the
     * jobs themselves: every attempt is claimed exactly once.
     */
    public function handle(WebhookSender $sender): int
    {
        $queued = 0;

        WebhookDelivery::query()
            ->where('status', WebhookDeliveryStatus::Pending->value)
            // A minute of grace: the job that was queued for it gets to go first.
            ->where('next_attempt_at', '<=', now()->subMinute())
            ->where(fn ($query) => $query->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<', now()))
            ->orderBy('next_attempt_at')
            ->limit(500)
            ->pluck('id')
            ->each(function (string $id) use (&$queued) {
                DeliverWebhookJob::dispatch($id);
                $queued++;
            });

        $disabled = 0;

        WebhookEndpoint::query()
            ->where('status', WebhookEndpointStatus::Enabled->value)
            ->where('failing_since', '<=', now()->subDays(min(DeliveryPolicy::warnAfterDays(), DeliveryPolicy::disableAfterDays())))
            ->get()
            ->each(function (WebhookEndpoint $endpoint) use ($sender, &$disabled) {
                $disabled += $sender->reviewHealth($endpoint) ? 1 : 0;
            });

        $pruned = WebhookDelivery::query()
            ->where('created_at', '<', now()->subDays(DeliveryPolicy::retentionDays()))
            ->where('status', '!=', WebhookDeliveryStatus::Pending->value)
            ->delete();

        $this->info("Queued {$queued} delivery(ies); disabled {$disabled} endpoint(s); deleted {$pruned} old delivery(ies).");

        return self::SUCCESS;
    }
}
