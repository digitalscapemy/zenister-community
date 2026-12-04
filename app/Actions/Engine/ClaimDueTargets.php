<?php

namespace App\Actions\Engine;

use App\Enums\PostTargetStatus;
use App\Posts\PublishingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Claims the targets whose time has come: each becomes `queued` with a new
 * lease token and a lease that expires. See docs/ARCHITECTURE.md sections
 * 5.1 and 5.2.
 *
 * Two kinds of rows are due:
 *   - scheduled, retrying or processing with `due_at` reached;
 *   - queued or publishing whose lease ran out (the job was lost or the
 *     worker died): they are claimed again and resume from their checkpoints.
 *
 * Every row is claimed exactly once, however many dispatchers run at the
 * same moment. On Postgres one statement does it with `FOR UPDATE SKIP
 * LOCKED`. Elsewhere each row is claimed by an update that repeats the
 * "is it due" condition, so a second claimer changes nothing.
 */
class ClaimDueTargets
{
    private const DUE = ['scheduled', 'retrying', 'processing'];

    private const LEASED = ['queued', 'publishing'];

    /**
     * @param  string|null  $postId  Only this post's targets (used right after "Publish now").
     * @param  string|null  $channelId  Only this channel's targets (used to wake a post that waited behind another).
     * @return list<array{id: string, lease_token: string, platform: string|null}>
     */
    public function handle(?int $limit = null, ?string $postId = null, ?string $channelId = null): array
    {
        $limit ??= PublishingPolicy::claimBatch();
        $now = CarbonImmutable::now();

        return DB::connection()->getDriverName() === 'pgsql'
            ? $this->claimWithSkipLocked($limit, $postId, $channelId, $now)
            : $this->claimOneByOne($limit, $postId, $channelId, $now);
    }

    /**
     * One statement: the rows are locked as they are picked, and rows
     * another claimer has locked at that moment are skipped, not waited
     * for. Run by tests/Postgres only (the rest of the suite is on SQLite).
     *
     * @return list<array{id: string, lease_token: string, platform: string|null}>
     */
    private function claimWithSkipLocked(int $limit, ?string $postId, ?string $channelId, CarbonImmutable $now): array
    {
        $stamp = $now->toDateTimeString();
        $due = "'".implode("','", self::DUE)."'";
        $leased = "'".implode("','", self::LEASED)."'";

        $rows = DB::select(
            <<<SQL
            WITH due AS (
                SELECT id FROM post_targets
                WHERE ((status IN ({$due}) AND due_at <= ?) OR (status IN ({$leased}) AND lease_expires_at < ?))
                  AND (CAST(? AS uuid) IS NULL OR post_id = CAST(? AS uuid))
                  AND (CAST(? AS uuid) IS NULL OR channel_id = CAST(? AS uuid))
                ORDER BY due_at NULLS FIRST
                LIMIT ?
                FOR UPDATE SKIP LOCKED
            )
            UPDATE post_targets AS t
            SET status = 'queued',
                lease_token = gen_random_uuid(),
                lease_expires_at = ?,
                claimed_at = ?,
                updated_at = ?
            FROM due
            WHERE t.id = due.id
            RETURNING t.id, t.lease_token, t.platform
            SQL,
            [$stamp, $stamp, $postId, $postId, $channelId, $channelId, $limit, PublishingPolicy::leaseExpiry()->toDateTimeString(), $stamp, $stamp],
        );

        $claimed = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $claimed[] = ['id' => (string) $row['id'], 'lease_token' => (string) $row['lease_token'], 'platform' => isset($row['platform']) ? (string) $row['platform'] : null];
        }

        return $claimed;
    }

    /**
     * The portable way (sqlite in tests).
     *
     * @return list<array{id: string, lease_token: string, platform: string|null}>
     */
    private function claimOneByOne(int $limit, ?string $postId, ?string $channelId, CarbonImmutable $now): array
    {
        $ids = $this->due($postId, $channelId, $now)->orderBy('due_at')->limit($limit)->pluck('platform', 'id');

        $claimed = [];

        foreach ($ids as $id => $platform) {
            $token = (string) Str::uuid();

            // The condition again: whoever gets here second finds the row no longer due.
            $updated = $this->due($postId, $channelId, $now)->where('id', $id)->update([
                'status' => PostTargetStatus::Queued->value,
                'lease_token' => $token,
                'lease_expires_at' => PublishingPolicy::leaseExpiry(),
                'claimed_at' => $now,
                'updated_at' => $now,
            ]);

            if ($updated === 1) {
                $claimed[] = ['id' => (string) $id, 'lease_token' => $token, 'platform' => $platform === null ? null : (string) $platform];
            }
        }

        return $claimed;
    }

    private function due(?string $postId, ?string $channelId, CarbonImmutable $now): Builder
    {
        return DB::table('post_targets')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $due) => $due->whereIn('status', self::DUE)->where('due_at', '<=', $now))
                ->orWhere(fn (Builder $leased) => $leased->whereIn('status', self::LEASED)->where('lease_expires_at', '<', $now)))
            ->when($postId !== null, fn (Builder $query) => $query->where('post_id', $postId))
            ->when($channelId !== null, fn (Builder $query) => $query->where('channel_id', $channelId));
    }
}
