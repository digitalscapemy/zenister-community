<?php

namespace App\Actions\Flows;

use App\Flows\Feeds\FeedProblem;
use App\Flows\Feeds\FeedReader;
use App\Flows\FlowEngine;
use App\Flows\TriggerContexts;
use App\Models\Source;
use App\Models\SourceItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Check a feed for new items and set off the flows that listen to it.
 *
 * - An item is known by the hash of its GUID (or its link): it is written
 *   to `source_items` once, and only that first sighting can trigger.
 * - The first reading of a feed only remembers what is there.
 * - An item dated before the feed was added never triggers, however late
 *   it shows up, and neither do more than a handful of items from one
 *   check: a feed that republishes its archive does not flood a workspace.
 * - A feed that cannot be read is tried again later, further apart each
 *   time, and shown as failing after a few misses.
 */
class PollSource
{
    public function __construct(private FeedReader $reader, private FlowEngine $engine) {}

    /**
     * @return array{ok: bool, new: int, triggered: int, error: string|null}
     */
    public function handle(Source $source): array
    {
        try {
            $result = $this->reader->read($source->url, $source->etag, $source->last_modified);
        } catch (FeedProblem $e) {
            return $this->failed($source, $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->failed($source, 'The feed could not be read.');
        }

        return $this->record($source, $result);
    }

    /**
     * Take in one reading of a feed.
     *
     * @param  array{modified: bool, etag: string|null, last_modified: string|null, feed: array{title: string|null, site_url: string|null, items: list<array<string, mixed>>}|null}  $result
     * @return array{ok: bool, new: int, triggered: int, error: string|null}
     */
    public function record(Source $source, array $result): array
    {
        $baseline = $source->baselined_at === null;
        $fresh = [];
        $new = 0;

        if ($result['feed'] !== null) {
            $items = [];

            // Oldest first, so flows run in the order the items were published.
            foreach (array_reverse($result['feed']['items']) as $item) {
                $items[hash('sha256', (string) $item['guid'])] = $item;
            }

            $known = $items === [] ? [] : SourceItem::query()
                ->where('source_id', $source->id)
                ->whereIn('guid_hash', array_keys($items))
                ->pluck('guid_hash')
                ->flip()
                ->all();

            $room = (int) config('flows.sources.max_items_per_poll');

            foreach ($items as $hash => $item) {
                if (isset($known[$hash])) {
                    continue;
                }

                $published = $item['published_at'] instanceof CarbonImmutable ? $item['published_at'] : null;
                $triggers = ! $baseline && $room > 0 && ($published === null || $source->created_at === null || $published->gte($source->created_at));

                try {
                    // In a transaction of its own: a refused insert must not spoil the caller's.
                    $row = DB::transaction(fn () => SourceItem::query()->create([
                        'team_id' => $source->team_id,
                        'source_id' => $source->id,
                        'guid_hash' => $hash,
                        'url' => $item['url'],
                        'title' => $item['title'],
                        'summary' => $item['summary'],
                        'author' => $item['author'] === null ? null : Str::limit((string) $item['author'], 200, ''),
                        'image_url' => $item['image_url'],
                        'published_at' => $published,
                        'triggered' => $triggers,
                    ]));
                } catch (UniqueConstraintViolationException) {
                    // Another check of the same feed got there first.
                    continue;
                }

                $new++;

                if ($triggers) {
                    $room--;
                    $fresh[] = $row;
                }
            }

            $source->title ??= $result['feed']['title'];
            $source->site_url = $result['feed']['site_url'] ?? $source->site_url;
        }

        $source->forceFill([
            'status' => Source::ACTIVE,
            'etag' => $result['etag'],
            'last_modified' => $result['last_modified'],
            'baselined_at' => $source->baselined_at ?? now(),
            'last_polled_at' => now(),
            'last_item_at' => SourceItem::query()->where('source_id', $source->id)->max('published_at') ?? $source->last_item_at,
            'next_poll_at' => now()->addSeconds($source->poll_interval_seconds),
            'lease_expires_at' => null,
            'failures' => 0,
            'last_error' => null,
        ])->save();

        foreach ($fresh as $item) {
            $this->engine->fire($source->team, TriggerContexts::forItem($source, $item));
        }

        return ['ok' => true, 'new' => $new, 'triggered' => count($fresh), 'error' => null];
    }

    /**
     * Take a feed for one check. Only one caller gets it, and only when it is due.
     */
    public function claim(string $sourceId): bool
    {
        return Source::query()
            ->whereKey($sourceId)
            ->where('next_poll_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<', now()))
            ->update(['lease_expires_at' => now()->addMinutes(5)]) === 1;
    }

    /**
     * @return array{ok: bool, new: int, triggered: int, error: string|null}
     */
    private function failed(Source $source, string $error): array
    {
        $failures = $source->failures + 1;

        // Further apart each time, a day at most.
        $wait = min($source->poll_interval_seconds * (2 ** min($failures, 6)), 86400);

        $source->forceFill([
            'status' => $failures >= (int) config('flows.sources.failing_after') ? Source::FAILING : $source->status,
            'failures' => min($failures, 65000),
            'last_error' => Str::limit($error, 500, ''),
            'last_polled_at' => now(),
            'next_poll_at' => now()->addSeconds($wait),
            'lease_expires_at' => null,
        ])->save();

        return ['ok' => false, 'new' => 0, 'triggered' => 0, 'error' => $error];
    }
}
