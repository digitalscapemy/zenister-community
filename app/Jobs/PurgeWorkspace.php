<?php

namespace App\Jobs;

use App\Audit\Audit;
use App\Billing\Subscriptions;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Enums\ChannelStatus;
use App\Enums\MediaStatus;
use App\Mcp\OAuth\Scopes;
use App\Media\MediaStorage;
use App\Models\Channel;
use App\Models\ChannelCredential;
use App\Models\Media;
use App\Models\Team;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Throwable;

/**
 * Really remove a deleted workspace (App\Actions\Teams\DeleteTeam put it out
 * of reach already). In this order, each step safe to run again:
 *
 *  1. platform tokens are revoked where the connector can (best effort) and
 *     deleted here;
 *  2. media files and their variants leave storage;
 *  3. the big tables are emptied one statement each;
 *  4. connected apps (MCP) lose their tokens for this workspace;
 *  5. a paid subscription stops being charged at its gateway;
 *  6. the workspace row is deleted for good, which removes everything else
 *     through the foreign keys (`team_id ... on delete cascade`).
 *
 * Kept on purpose: `invoices` and `payments` (accounting records; their
 * `team_id` becomes null) and the workspace's audit entries (they leave with
 * the audit log's retention, config/retention.php).
 *
 * When the gateway cannot be reached the job fails after the data is gone
 * and is tried again: the workspace row is only deleted once nothing can be
 * charged any more.
 */
class PurgeWorkspace implements ShouldQueue
{
    use Queueable;

    public int $tries = 12;

    // Below the queue's retry_after (90 s). A purge that needs longer hands itself back (see outOfTime()).
    public int $timeout = 80;

    /** Seconds one run may work before it hands the rest to the next run. */
    private const BUDGET = 50;

    /**
     * Tables with many rows per workspace, children first. Everything not
     * listed goes with the workspace row.
     */
    private const BIG_TABLES = [
        'webhook_deliveries',
        'inbox_messages',
        'inbox_notes',
        'inbox_threads',
        'post_metrics_daily',
        'channel_metrics_daily',
        'flow_runs',
        'source_items',
        'batch_rows',
        'publish_steps',
        'publish_attempts',
        'post_media',
        'post_targets',
        'posts',
    ];

    private float $startedAt = 0.0;

    public function __construct(public int $teamId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(ConnectorRegistry $registry, ChannelContexts $contexts, MediaStorage $storage, Subscriptions $subscriptions): void
    {
        $this->startedAt = microtime(true);

        // Only a workspace that was deleted: this job never deletes a live one.
        $team = Team::onlyTrashed()->find($this->teamId);

        if ($team === null) {
            return;
        }

        $revoked = $this->forgetChannelTokens($team, $registry, $contexts);

        if (! $this->removeFiles($team, $storage)) {
            $this->release(5);

            return;
        }

        foreach (self::BIG_TABLES as $table) {
            if ($this->outOfTime()) {
                $this->release(5);

                return;
            }

            DB::table($table)->where('team_id', $team->id)->delete();
        }

        $this->revokeConnectedApps($team);

        // Throws when the gateway cannot be reached: the job is retried and the row stays until it worked.
        $subscriptions->stopCharging($team);

        DB::transaction(function () use ($team, $revoked) {
            Audit::system('workspace.purged', $team, ['channels_revoked' => $revoked], $team, $team->name);

            $team->forceDelete();
        });
    }

    /**
     * Ask each platform to forget the tokens, then delete them here. Tokens
     * another connected channel still shares (a sibling from the same
     * sign-in, possibly in another workspace) are not revoked.
     */
    private function forgetChannelTokens(Team $team, ConnectorRegistry $registry, ChannelContexts $contexts): int
    {
        $revoked = 0;

        Channel::query()
            ->where('team_id', $team->id)
            ->whereHas('credential')
            ->with(['credential', 'connectorApp'])
            ->chunkById(50, function ($channels) use ($registry, $contexts, &$revoked) {
                foreach ($channels as $channel) {
                    /** @var Channel $channel */
                    $credential = $channel->credential;

                    // Tokens shared with another channel of this workspace are revoked once, with the last copy.
                    $sharedHere = $credential !== null && $credential->grant_key !== null && ChannelCredential::query()
                        ->where('grant_key', $credential->grant_key)
                        ->where('channel_id', '!=', $channel->id)
                        ->whereHas('channel', fn ($query) => $query->where('team_id', $channel->team_id))
                        ->exists();

                    if ($credential !== null && ! $sharedHere && $registry->has($channel->platform) && $contexts->siblings($credential)->isEmpty()) {
                        try {
                            $registry->get($channel->platform)->auth()->revoke($contexts->for($channel));
                            $revoked++;
                        } catch (Throwable) {
                            // The platform not answering must never keep the tokens here.
                        }
                    }

                    $channel->credential()->delete();

                    // Straight to the table: the channel's observers (posts back to draft, webhooks) have nothing left to act on.
                    DB::table('channels')->where('id', $channel->id)->update([
                        'status' => ChannelStatus::Disconnected->value,
                        'disconnected_at' => $channel->disconnected_at ?? now(),
                    ]);
                }
            });

        return $revoked;
    }

    /**
     * Remove every stored file of the workspace. False when time ran out.
     */
    private function removeFiles(Team $team, MediaStorage $storage): bool
    {
        while (true) {
            $batch = Media::query()->where('team_id', $team->id)->with('variants')->limit(100)->get();

            if ($batch->isEmpty()) {
                return true;
            }

            foreach ($batch as $media) {
                try {
                    if ($media->status === MediaStatus::AwaitingUpload) {
                        $storage->abortUpload($media);
                    }

                    $storage->delete([$media->storage_key, ...$media->variantKeys()]);
                } catch (Throwable $e) {
                    // A file storage will not give up is reported; the row still goes.
                    report($e);
                }
            }

            DB::table('media_variants')->whereIn('media_id', $batch->modelKeys())->delete();
            DB::table('media')->whereIn('id', $batch->modelKeys())->delete();

            if ($this->outOfTime()) {
                return false;
            }
        }
    }

    /**
     * Tokens connected apps hold for this workspace (scope `ws:{id}`).
     */
    private function revokeConnectedApps(Team $team): void
    {
        $ids = Passport::token()->newQuery()
            ->where('scopes', 'like', '%ws:'.$team->id.'"%')
            ->get()
            ->filter(fn (Token $token) => Scopes::workspaceId((array) $token->scopes) === $team->id)
            ->map(fn (Token $token) => (string) $token->getKey())
            ->all();

        if ($ids === []) {
            return;
        }

        Passport::refreshToken()->newQuery()->whereIn('access_token_id', $ids)->delete();
        Passport::token()->newQuery()->whereIn('id', $ids)->delete();
    }

    private function outOfTime(): bool
    {
        return microtime(true) - $this->startedAt > self::BUDGET;
    }
}
