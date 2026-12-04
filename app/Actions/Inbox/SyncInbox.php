<?php

namespace App\Actions\Inbox;

use App\Actions\Engine\RefreshChannelToken;
use App\Connectors\Contracts\InboxWebhooks;
use App\Connectors\Inbox\InboxKind;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ConnectorException;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\ChannelStatus;
use App\Inbox\InboxSources;
use App\Models\Channel;
use App\Models\InboxSyncState;
use Carbon\CarbonImmutable;

/**
 * Pull one kind of conversation for one channel and store what came back.
 * The polling half of docs/ARCHITECTURE.md section 7.1: it runs on a
 * schedule for every source and is what makes up for a webhook that was
 * missed or never set up.
 *
 * A failure is written on the channel's sync state and tried again later
 * with a growing delay. It never changes the channel itself: whether a
 * channel needs a reconnect is the health check's call, and a missing inbox
 * permission must not stop the channel from publishing.
 */
class SyncInbox
{
    public const SYNCED = 'synced';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    public function __construct(
        private InboxSources $sources,
        private RefreshChannelToken $tokens,
        private IngestInboxItems $ingest,
        private Entitlements $entitlements,
    ) {}

    public function handle(Channel $channel, InboxKind $kind): string
    {
        $source = $this->sources->source($channel->platform);
        $manifest = $source?->inboxManifest();

        if ($source === null || $manifest === null || ! $manifest->polling || ! $manifest->has($kind)
            || ! $manifest->appliesTo($channel->kind)
            || $channel->disconnected_at !== null
            || ! in_array($channel->status, [ChannelStatus::Active, ChannelStatus::Paused], true)
            || $this->sources->missingScopes($channel, $kind) !== []
            || ! $this->entitlements->for($channel->team)->allows(Feature::Inbox)
            // The plan does not offer this platform (any more).
            || ! $this->sources->inPlan($channel)) {
            return self::SKIPPED;
        }

        $state = InboxSyncState::query()->firstOrCreate(['channel_id' => $channel->id, 'stream' => $kind->value]);
        $startedAt = CarbonImmutable::now();

        // The inbox starts when the channel was connected: what was said before
        // that is not pulled in (config inbox.backfill_days reaches further back).
        $connectedAt = self::connectedAt($channel);
        $backfill = (int) config('inbox.backfill_days', 0);

        $since = $state->last_synced_at === null
            ? ($backfill > 0 ? $startedAt->subDays($backfill) : $connectedAt)
            : CarbonImmutable::instance($state->last_synced_at)->subMinutes(max(0, (int) config('inbox.overlap_minutes', 360)));

        try {
            $ctx = $this->tokens->freshContext($channel);

            if ($manifest->webhook && $source instanceof InboxWebhooks) {
                $this->subscribe($channel, $source, $ctx);
            }

            $cursor = $state->cursor ?? [];

            for ($page = 0; $page < max(1, (int) config('inbox.max_pages', 5)); $page++) {
                $result = $source->inboxPull($ctx, $kind, $since, $cursor);

                // Platforms answer "since" loosely (Threads lists the replies under
                // recent posts, whatever their age), so older items are dropped here.
                $this->ingest->handle($channel, array_values(array_filter($result->items, fn ($item) => $item->kind === $kind
                    && ($backfill > 0 || $item->removed || $item->sentAt->greaterThanOrEqualTo($connectedAt)))));

                $cursor = $result->cursor;

                if (! $result->more) {
                    break;
                }
            }
        } catch (ConnectorException $e) {
            $failures = $state->failures + 1;
            $delay = $e->retryAfter ?? min((int) config('inbox.max_backoff_seconds', 3600), $manifest->pollSeconds * (2 ** min($failures, 6)));

            $state->forceFill([
                'failures' => $failures,
                'last_error' => $e->getMessage(),
                'last_error_kind' => $e->kind->value,
                'next_sync_at' => $startedAt->addSeconds(max(60, $delay)),
            ])->save();

            return self::FAILED;
        }

        $state->forceFill([
            'cursor' => $cursor === [] ? null : $cursor,
            'last_synced_at' => $startedAt,
            'next_sync_at' => $startedAt->addSeconds(max(60, $manifest->pollSeconds)),
            'failures' => 0,
            'last_error' => null,
            'last_error_kind' => null,
        ])->save();

        return self::SYNCED;
    }

    /**
     * Subscribe the channel to the app's webhook, once, when a superadmin
     * has set the webhook up (a verify token is saved). Not being able to
     * subscribe is not a reason to stop polling.
     */
    /**
     * When the channel was first connected (a reconnect keeps the row), with a
     * few minutes of slack so a comment written while connecting still comes in.
     */
    private static function connectedAt(Channel $channel): CarbonImmutable
    {
        return CarbonImmutable::instance($channel->created_at ?? now())->subMinutes(5);
    }

    private function subscribe(Channel $channel, InboxWebhooks $source, ChannelContext $ctx): void
    {
        if ($ctx->app->get('webhook_verify_token') === null && $ctx->app->get('webhook_secret') === null) {
            return;
        }

        $state = InboxSyncState::query()->firstOrCreate(['channel_id' => $channel->id, 'stream' => InboxSyncState::WEBHOOK]);

        if ($state->last_synced_at !== null || ($state->next_sync_at !== null && $state->next_sync_at->isFuture())) {
            return;
        }

        try {
            $source->subscribeWebhook($ctx);
        } catch (ConnectorException $e) {
            $state->forceFill([
                'failures' => $state->failures + 1,
                'last_error' => $e->getMessage(),
                'last_error_kind' => $e->kind->value,
                'next_sync_at' => now()->addHours(6),
            ])->save();

            return;
        }

        $state->forceFill(['last_synced_at' => now(), 'next_sync_at' => null, 'failures' => 0, 'last_error' => null, 'last_error_kind' => null])->save();
    }
}
