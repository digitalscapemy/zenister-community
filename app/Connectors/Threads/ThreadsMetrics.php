<?php

namespace App\Connectors\Threads;

use App\Connectors\Contracts\PostHistorySource;
use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Metrics\MetricsReader;
use App\Connectors\OAuth\MetaGraph;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelMetrics;
use App\Connectors\Runtime\MetricSet;
use App\Connectors\Runtime\PostPage;
use App\Connectors\Runtime\RemotePost;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Threads insights (`threads_manage_insights`).
 *
 * Channel: views per day and the follower count from `threads_insights`.
 * Posts: views, likes, replies, reposts, quotes and shares per post.
 * Threads has no reach and no link clicks.
 *
 * History: `/{user}/threads` lists every post of the profile, newest first,
 * 100 a page, back to the first one (replies are listed elsewhere and are
 * not read). Reposts are listed too, as REPOST_FACADE; they have no numbers.
 */
final class ThreadsMetrics extends MetricsReader implements PostHistorySource
{
    private const GRAPH = 'https://graph.threads.net';

    /** The most posts `/{user}/threads` returns in one page. */
    private const PAGE_SIZE = 100;

    protected function label(): string
    {
        return 'Threads';
    }

    public function metrics(): MetricsProfile
    {
        return new MetricsProfile(
            channel: ['impressions', 'followers'],
            post: ['impressions', 'engagement'],
            historyDays: 90,
            maxRangeDays: 90,
            correctionDays: 2,
            postBatch: 1,
            postLimit: 50,
            notes: [
                'impressions' => 'Views of the profile\'s posts.',
                'reach' => 'Threads does not report reach.',
                'clicks' => 'Threads does not report link clicks.',
            ],
        );
    }

    public function channelMetrics(ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $to): ChannelMetrics
    {
        $insights = $this->graph($ctx, $ctx->channel->external_id.'/threads_insights', [
            'metric' => 'views,followers_count',
            'since' => $from->getTimestamp(),
            'until' => $to->addDay()->getTimestamp(),
        ]);

        $wanted = array_flip(self::dayKeys($from, $to));
        $followers = null;
        $days = [];

        foreach ((array) ($insights['data'] ?? []) as $series) {
            $name = (string) ($series['name'] ?? '');

            if ($name === 'followers_count') {
                $followers = self::int($series['total_value']['value'] ?? null);
            }

            if ($name !== 'views') {
                continue;
            }

            foreach ((array) ($series['values'] ?? []) as $point) {
                $day = self::metaDay($point['end_time'] ?? null);

                if ($day !== null && isset($wanted[$day])) {
                    $days[$day] = new MetricSet(impressions: self::int($point['value'] ?? null));
                }
            }
        }

        return new ChannelMetrics($followers, $days);
    }

    public function postMetrics(ChannelContext $ctx, array $externalIds): array
    {
        $metrics = [];

        foreach ($externalIds as $id) {
            $insights = $this->graph($ctx, "{$id}/insights", ['metric' => 'views,likes,replies,reposts,quotes,shares']);
            $values = [];

            foreach ((array) ($insights['data'] ?? []) as $series) {
                $values[(string) ($series['name'] ?? '')] = self::int($series['values'][0]['value'] ?? $series['total_value']['value'] ?? null);
            }

            $metrics[$id] = MetricSet::of(
                impressions: $values['views'] ?? null,
                parts: [
                    'likes' => $values['likes'] ?? null,
                    'comments' => $values['replies'] ?? null,
                    'shares' => self::sum($values['reposts'] ?? null, $values['quotes'] ?? null, $values['shares'] ?? null),
                ],
            );
        }

        return $metrics;
    }

    public function listPosts(ChannelContext $ctx, ?string $cursor = null): PostPage
    {
        $answer = $this->graph($ctx, $ctx->channel->external_id.'/threads', array_filter([
            'fields' => 'id,text,timestamp,permalink,media_type,media_product_type,is_quote_post',
            'limit' => self::PAGE_SIZE,
            'after' => $cursor,
        ], fn ($value) => $value !== null && $value !== ''));

        $posts = [];

        foreach ((array) ($answer['data'] ?? []) as $item) {
            $id = (string) ($item['id'] ?? '');
            $publishedAt = self::time($item['timestamp'] ?? null);

            if ($id === '' || $publishedAt === null) {
                continue;
            }

            $type = is_string($item['media_type'] ?? null) ? $item['media_type'] : null;

            $posts[] = new RemotePost(
                externalId: $id,
                publishedAt: $publishedAt,
                kind: match (true) {
                    $type === 'REPOST_FACADE' => 'repost',
                    (bool) ($item['is_quote_post'] ?? false) => 'quote',
                    default => 'post',
                },
                text: is_string($item['text'] ?? null) && $item['text'] !== '' ? $item['text'] : null,
                permalink: is_string($item['permalink'] ?? null) ? $item['permalink'] : null,
                mediaType: $type === null ? null : strtolower($type),
            );
        }

        $after = $answer['paging']['cursors']['after'] ?? null;

        // An empty page, no cursor, or the same cursor again: the first post has been read.
        $next = (array) ($answer['data'] ?? []) === [] || ! is_string($after) || $after === '' || $after === $cursor ? null : $after;

        return new PostPage($posts, $next);
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function graph(ChannelContext $ctx, string $path, array $query): array
    {
        $url = self::GRAPH.'/'.($ctx->app->apiVersion ?? ThreadsConnector::DEFAULT_API_VERSION).'/'.$path;

        return MetaGraph::get($this->label(), $url, $this->token($ctx), $query);
    }
}
