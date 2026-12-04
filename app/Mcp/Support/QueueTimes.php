<?php

namespace App\Mcp\Support;

use Carbon\CarbonImmutable;

/**
 * Queue slots as tools answer with them: the instant in UTC and the same
 * moment on the workspace's clock.
 */
final class QueueTimes
{
    /**
     * @param  list<CarbonImmutable>  $times
     * @return list<array{at: string, local_time: string}>
     */
    public static function present(array $times, string $timezone): array
    {
        return array_map(fn (CarbonImmutable $at) => [
            'at' => $at->utc()->toIso8601String(),
            'local_time' => $at->setTimezone($timezone)->toIso8601String(),
        ], $times);
    }
}
