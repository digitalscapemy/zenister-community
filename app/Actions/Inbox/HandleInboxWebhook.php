<?php

namespace App\Actions\Inbox;

use App\Connectors\Inbox\InboxEvent;
use App\Connectors\Inbox\InboxKind;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\ChannelStatus;
use App\Inbox\InboxSources;
use App\Jobs\Inbox\SyncInboxJob;
use App\Models\Channel;

/**
 * Store what a verified platform webhook said. The same account can be
 * connected in several workspaces: each of its channels gets the items.
 *
 * Runs in a job; the webhook request itself only verifies and queues.
 */
class HandleInboxWebhook
{
    public function __construct(
        private InboxSources $sources,
        private IngestInboxItems $ingest,
        private Entitlements $entitlements,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return int How many new inbound messages were stored.
     */
    public function handle(string $platform, array $payload): int
    {
        $webhooks = $this->sources->webhooks($platform);

        if ($webhooks === null) {
            return 0;
        }

        /** @var array<string, list<InboxEvent>> $byAccount */
        $byAccount = [];

        foreach ($webhooks->parseWebhook($payload) as $event) {
            $byAccount[$event->accountExternalId][] = $event;
        }

        if ($byAccount === []) {
            return 0;
        }

        $channels = Channel::query()
            ->connected()
            ->where('platform', $platform)
            ->whereIn('external_id', array_map('strval', array_keys($byAccount)))
            ->whereIn('status', [ChannelStatus::Active->value, ChannelStatus::Paused->value])
            ->with('team')
            ->get();

        $stored = 0;

        foreach ($channels as $channel) {
            if (! $this->entitlements->for($channel->team)->allows(Feature::Inbox)) {
                continue;
            }

            $kinds = $this->sources->kindsFor($channel);
            $items = [];
            $refresh = [];

            foreach ($byAccount[$channel->external_id] ?? [] as $event) {
                if ($event->item !== null && in_array($event->item->kind, $kinds, true)) {
                    $items[] = $event->item;
                }

                if ($event->refresh !== null && in_array($event->refresh, $kinds, true)) {
                    $refresh[$event->refresh->value] = $event->refresh;
                }
            }

            $stored += $this->ingest->handle($channel, $items);

            /** @var InboxKind $kind */
            foreach ($refresh as $kind) {
                SyncInboxJob::dispatch($channel->id, $kind->value);
            }
        }

        return $stored;
    }
}
