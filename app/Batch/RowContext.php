<?php

namespace App\Batch;

use App\Models\Channel;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What every row of one batch is checked against. Built once for a batch
 * (RowChecker::context), then reused for each of its rows.
 */
final class RowContext
{
    /**
     * @param  Collection<string, Channel>  $channels  Every channel of the workspace, by ID.
     * @param  list<string>  $defaultChannelIds  Where a row goes when it names no channel.
     * @param  array<string, string>  $mediaMap  Media link => the media file it was imported as.
     * @param  array<string, array{post_type: string|null, options: array<string, mixed>}>  $channelOptions  The batch's platform options for each channel (ChannelDefaults).
     */
    public function __construct(
        public readonly Team $team,
        public readonly string $timezone,
        public readonly Collection $channels,
        public readonly array $defaultChannelIds,
        public array $mediaMap,
        public readonly CarbonImmutable $now,
        public readonly array $channelOptions = [],
    ) {}
}
