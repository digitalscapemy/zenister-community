<?php

namespace App\Api\Posts;

use App\Api\PublicId;
use App\Posts\ValidationReport;

/**
 * A post's validation report (App\Posts\PostValidator, the same check the
 * composer shows) as the `issues[]` of docs/API.md section 2.3.
 */
final class Preflight
{
    /**
     * @param  list<string>|null  $channelOrder  Channel IDs in the order the request listed its targets; default: the order of the post's targets.
     * @return list<array{target_index: int|null, channel_id: string|null, severity: string, code: string, field: string, message: string, limit: int|null, actual: int|null}>
     */
    public static function issues(ValidationReport $report, ?array $channelOrder = null): array
    {
        $channelOrder ??= array_map(
            fn (array $channel) => (string) ($channel['channel_id'] ?? ''),
            $report->toArray()['channels'],
        );

        $index = array_flip($channelOrder);

        return array_map(fn (array $issue) => [
            'target_index' => $issue['channel_id'] === null ? null : ($index[$issue['channel_id']] ?? null),
            'channel_id' => PublicId::encode(PublicId::CHANNEL, $issue['channel_id']),
            'severity' => $issue['severity'],
            'code' => $issue['code'],
            'field' => $issue['field'],
            'message' => $issue['message'],
            'limit' => $issue['limit'],
            'actual' => $issue['actual'],
        ], $report->issues());
    }
}
