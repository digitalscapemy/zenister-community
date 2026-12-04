<?php

namespace App\Api;

use App\Models\Team;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * How many requests a minute a workspace may send to the API and to /mcp,
 * set by how many channels it has connected (config/api.php `rate_tiers`).
 * 60, 600 or 1,200 a minute.
 *
 * The channel count is cached for a minute, so a workspace that connects
 * its third channel moves up within a minute.
 */
final class RateTier
{
    private const CACHE_SECONDS = 60;

    public static function perMinute(Team $team): int
    {
        $channels = Cache::remember(
            "rate-tier:channels:{$team->id}",
            self::CACHE_SECONDS,
            fn (): int => DB::table('channels')->where('team_id', $team->id)->whereNull('disconnected_at')->count(),
        );

        return self::forChannels((int) $channels);
    }

    /**
     * Requests a second on the `heavy` bucket (insights and other reads that
     * fan out): a sixtieth of the minute's, never under 6, so a dashboard
     * that sends several at once is not held.
     */
    public static function heavyPerSecond(Team $team): int
    {
        return max(6, intdiv(self::perMinute($team), 60));
    }

    public static function forChannels(int $channels): int
    {
        $limit = 0;

        foreach ((array) config('api.rate_tiers') as $tier) {
            if ($channels >= (int) $tier['from_channels']) {
                $limit = (int) $tier['per_minute'];
            }
        }

        return max(1, $limit);
    }
}
