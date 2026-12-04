<?php

namespace App\Actions\Engine;

use App\Posts\PublishingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One worker at a time talks to a platform for a channel.
 *
 * The lock is a lease on the channel's row: a token and the moment it runs
 * out (`channels.publish_lock_token`, `publish_lock_expires_at`). It is
 * taken with one conditional update, so it works the same on every
 * database, and a worker that died never blocks the channel for longer
 * than the lease: whoever comes after the expiry takes it over.
 *
 * The lock covers one RUN of a publish job, not the life of a target: a
 * target that waits for a platform to process a video has let go of it, so
 * a slow video does not keep the channel's other posts waiting.
 *
 * Written with the query builder on purpose: the lock is not the channel's
 * business state and must not wake ChannelObserver.
 */
class ChannelPublishLock
{
    /**
     * Take the lock. Returns the token to extend and release it with, or
     * null when another worker holds it.
     */
    public function acquire(string $channelId): ?string
    {
        $token = (string) Str::uuid();
        $now = CarbonImmutable::now();

        $taken = DB::table('channels')
            ->where('id', $channelId)
            ->where(fn (Builder $free) => $free
                ->whereNull('publish_lock_token')
                ->orWhereNull('publish_lock_expires_at')
                ->orWhere('publish_lock_expires_at', '<=', $now))
            ->update([
                'publish_lock_token' => $token,
                'publish_lock_expires_at' => $now->addSeconds(PublishingPolicy::channelLockSeconds()),
            ]);

        return $taken === 1 ? $token : null;
    }

    /**
     * Keep the lock for another lease. False when it is no longer ours.
     */
    public function extend(string $channelId, string $token): bool
    {
        return DB::table('channels')
            ->where('id', $channelId)
            ->where('publish_lock_token', $token)
            ->update(['publish_lock_expires_at' => CarbonImmutable::now()->addSeconds(PublishingPolicy::channelLockSeconds())]) === 1;
    }

    /**
     * Let go. Does nothing when the lock was taken over in the meantime.
     */
    public function release(string $channelId, string $token): void
    {
        DB::table('channels')
            ->where('id', $channelId)
            ->where('publish_lock_token', $token)
            ->update(['publish_lock_token' => null, 'publish_lock_expires_at' => null]);
    }

    /**
     * Whether some worker holds the channel right now.
     */
    public function held(string $channelId): bool
    {
        return DB::table('channels')
            ->where('id', $channelId)
            ->whereNotNull('publish_lock_token')
            ->where('publish_lock_expires_at', '>', CarbonImmutable::now())
            ->exists();
    }
}
