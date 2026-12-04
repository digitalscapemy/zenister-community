<?php

namespace App\Insights;

use App\Models\Channel;
use App\Models\ChannelPost;
use App\Models\InsightsSyncState;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Reading the full post history (`channel_posts`): a page of posts with
 * their numbers, how far the backfill of each channel has come, and an
 * analysis worked out here, so an assistant gets the patterns of thousands
 * of posts in one answer instead of the posts themselves.
 *
 * Callers check the plan and the role; this class only reads. Times are in
 * the workspace's timezone.
 */
class PostHistory
{
    public const SORTS = ['published_at', 'impressions', 'engagement', 'engagement_rate', 'likes', 'comments', 'shares'];

    /** Characters of a post's text an answer carries. */
    private const TEXT = 280;

    /** Length groups for "does a longer post do better": upper bound => label. */
    private const LENGTHS = [80 => '1-80', 200 => '81-200', 350 => '201-350', PHP_INT_MAX => '351+'];

    public function __construct(private MetricsSources $sources) {}

    /**
     * @param  list<string>|null  $channels  Null = every channel of the workspace.
     * @param  list<string>  $kinds
     * @return Builder<ChannelPost>
     */
    public function query(Team $team, ?array $channels, ?CarbonImmutable $from, ?CarbonImmutable $to, array $kinds = ChannelPost::OWN): Builder
    {
        return ChannelPost::query()
            ->withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->when($channels !== null, fn ($query) => $query->whereIn('channel_id', $channels))
            ->when($from !== null, fn ($query) => $query->where('published_at', '>=', $from->utc()))
            ->when($to !== null, fn ($query) => $query->where('published_at', '<', $to->utc()))
            ->whereIn('kind', $kinds);
    }

    /**
     * @param  Builder<ChannelPost>  $query
     * @return array{total: int, data: list<array<string, mixed>>}
     */
    public function list(Builder $query, string $timezone, string $sort, ?string $search, int $limit, int $offset): array
    {
        if ($search !== null && $search !== '') {
            $query->where('text', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%');
        }

        $total = (clone $query)->count();

        // Highest first, posts without the number last (the same on Postgres and SQLite).
        [$missing, $order] = match ($sort) {
            'impressions' => ['impressions IS NULL', 'impressions DESC'],
            'engagement' => ['engagement IS NULL', 'engagement DESC'],
            'engagement_rate' => ['(engagement * 1.0 / NULLIF(impressions, 0)) IS NULL', '(engagement * 1.0 / NULLIF(impressions, 0)) DESC'],
            'likes' => ['likes IS NULL', 'likes DESC'],
            'comments' => ['comments IS NULL', 'comments DESC'],
            'shares' => ['shares IS NULL', 'shares DESC'],
            default => [null, null],
        };

        $rows = $query
            ->when($missing !== null && $order !== null, fn ($q) => $q->orderByRaw($missing)->orderByRaw($order))
            ->orderByDesc('published_at')
            ->offset($offset)
            ->limit($limit)
            ->get();

        return ['total' => $total, 'data' => array_values(array_map(fn (ChannelPost $post) => $this->present($post, $timezone), $rows->all()))];
    }

    /**
     * How far the full history of each channel has come.
     *
     * @param  list<string>|null  $channels
     * @return list<array<string, mixed>>
     */
    public function status(Team $team, ?array $channels, string $timezone): array
    {
        $all = Channel::query()->withoutGlobalScopes()->where('team_id', $team->id)
            ->when($channels !== null, fn ($query) => $query->whereIn('id', $channels))
            ->orderBy('position')->orderBy('created_at')->get();

        $states = InsightsSyncState::query()->withoutGlobalScopes()->whereIn('channel_id', $all->pluck('id'))->get()->keyBy('channel_id');
        $supported = $this->sources->historyPlatforms();

        $counts = ChannelPost::query()->withoutGlobalScopes()->where('team_id', $team->id)
            ->whereIn('channel_id', $all->pluck('id'))
            ->groupBy('channel_id')
            ->selectRaw('channel_id, count(*) as posts, count(metrics_synced_at) as measured, min(published_at) as first_at, max(published_at) as last_at')
            ->get()->keyBy('channel_id');

        $out = [];

        foreach ($all as $channel) {
            $state = $states->get($channel->id);
            $count = $counts->get($channel->id);

            if (! in_array($channel->platform, $supported, true) && $count === null) {
                continue;
            }

            $out[] = [
                'channel_id' => $channel->id,
                'platform' => $channel->platform,
                'name' => $channel->name,
                'history' => match (true) {
                    ! in_array($channel->platform, $supported, true) => 'not_supported',
                    $state?->history_completed_at !== null => 'complete',
                    $state?->history_started_at !== null => 'importing',
                    default => 'not_started',
                },
                'posts' => (int) ($count->posts ?? 0),
                'posts_with_numbers' => (int) ($count->measured ?? 0),
                'first_post_at' => $this->time($count->first_at ?? null, $timezone),
                'last_post_at' => $this->time($count->last_at ?? null, $timezone),
                'completed_at' => $state?->history_completed_at?->setTimezone($timezone)->toIso8601String(),
                'error' => $state?->history_error,
            ];
        }

        return $out;
    }

    /**
     * The patterns of the posts a query picks.
     *
     * @param  Builder<ChannelPost>  $query
     * @return array<string, mixed>
     */
    public function analyze(Builder $query, string $timezone, int $top = 10): array
    {
        $max = max(1, (int) config('insights.history.max_posts', 20000));
        $count = (clone $query)->count();

        $posts = $query->orderByDesc('published_at')->limit($max)
            ->get(['id', 'channel_id', 'external_id', 'post_target_id', 'kind', 'media_type', 'text', 'permalink', 'published_at', 'impressions', 'engagement', 'likes', 'comments', 'shares', 'metrics_synced_at']);

        $measured = $posts->filter(fn (ChannelPost $post) => $post->impressions !== null || $post->engagement !== null)->values();

        $groups = ['month' => [], 'weekday' => [], 'hour' => [], 'media_type' => [], 'length' => [], 'kind' => []];

        foreach ($posts as $post) {
            $at = $post->published_at->setTimezone($timezone);
            $length = mb_strlen((string) $post->text);

            $keys = [
                'month' => $at->format('Y-m'),
                'weekday' => $at->format('l'),
                'hour' => $at->format('H'),
                'media_type' => $post->media_type ?? 'unknown',
                'length' => $length === 0 ? 'no text' : $this->lengthGroup($length),
                'kind' => $post->kind,
            ];

            foreach ($keys as $group => $key) {
                $groups[$group][$key][] = $post;
            }
        }

        ksort($groups['month']);
        // Media types and kinds: the most used first.
        uasort($groups['media_type'], fn (array $a, array $b) => count($b) <=> count($a));
        uasort($groups['kind'], fn (array $a, array $b) => count($b) <=> count($a));
        ksort($groups['hour']);
        $groups['weekday'] = array_merge(array_flip(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']), $groups['weekday']);
        $groups['weekday'] = array_filter($groups['weekday'], 'is_array');
        $groups['length'] = array_merge(array_fill_keys(['no text', ...array_values(self::LENGTHS)], null), $groups['length']);
        $groups['length'] = array_filter($groups['length'], 'is_array');

        $medianImpressions = $this->median($measured->pluck('impressions')->filter(fn ($v) => $v !== null)->all());
        // A post seen by a handful of people can have any rate: the rate ranking only counts posts seen at least as much as the middle one.
        $rateFloor = max(1, (int) ($medianImpressions ?? 1));

        $byRate = $measured
            ->filter(fn (ChannelPost $post) => $post->impressions !== null && $post->impressions >= $rateFloor && $post->engagement !== null)
            ->sortByDesc(fn (ChannelPost $post) => $post->engagement / $post->impressions)
            ->take($top);

        return [
            'posts' => $count,
            'posts_read' => $posts->count(),
            'posts_with_numbers' => $measured->count(),
            'first_post_at' => $this->time($posts->last()?->published_at, $timezone),
            'last_post_at' => $this->time($posts->first()?->published_at, $timezone),
            'overall' => $this->summary($posts->all()) + [
                'median_impressions' => $medianImpressions,
                'median_engagement' => $this->median($measured->pluck('engagement')->filter(fn ($v) => $v !== null)->all()),
            ],
            'by_month' => $this->grouped($groups['month']),
            'by_weekday' => $this->grouped($groups['weekday']),
            'by_hour' => $this->grouped($groups['hour']),
            'by_media_type' => $this->grouped($groups['media_type']),
            'by_text_length' => $this->grouped($groups['length']),
            'by_kind' => $this->grouped($groups['kind']),
            'top_by_engagement' => $measured->filter(fn (ChannelPost $post) => $post->engagement !== null)
                ->sortByDesc('engagement')->take($top)->map(fn (ChannelPost $post) => $this->present($post, $timezone))->values()->all(),
            'top_by_engagement_rate' => $byRate->map(fn (ChannelPost $post) => $this->present($post, $timezone))->values()->all(),
            'top_by_engagement_rate_min_impressions' => $rateFloor,
            'lowest_by_engagement' => $measured->filter(fn (ChannelPost $post) => $post->engagement !== null)
                ->sortBy('engagement')->take(min(5, $top))->map(fn (ChannelPost $post) => $this->present($post, $timezone))->values()->all(),
        ];
    }

    /**
     * @param  array<int|string, array<int, ChannelPost>>  $groups
     * @return list<array<string, mixed>>
     */
    private function grouped(array $groups): array
    {
        $out = [];

        foreach ($groups as $key => $posts) {
            $out[] = ['key' => (string) $key, ...$this->summary($posts)];
        }

        return $out;
    }

    /**
     * Counts, totals, averages per post with numbers, and the engagement
     * rate (engagement / impressions of the posts that have both, in %).
     *
     * @param  array<int, ChannelPost>  $posts
     * @return array<string, mixed>
     */
    private function summary(array $posts): array
    {
        $out = ['posts' => count($posts)];

        foreach (['impressions', 'engagement', 'likes', 'comments', 'shares'] as $metric) {
            $values = array_values(array_filter(array_map(fn (ChannelPost $post) => $post->{$metric}, $posts), fn ($v) => $v !== null));
            $out[$metric] = $values === [] ? null : (int) array_sum($values);
            $out["avg_{$metric}"] = $values === [] ? null : round(array_sum($values) / count($values), 1);
        }

        $both = array_filter($posts, fn (ChannelPost $post) => $post->impressions !== null && $post->engagement !== null);
        $seen = array_sum(array_map(fn (ChannelPost $post) => (int) $post->impressions, $both));
        $out['engagement_rate'] = $seen > 0 ? round(array_sum(array_map(fn (ChannelPost $post) => (int) $post->engagement, $both)) / $seen * 100, 2) : null;

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(ChannelPost $post, string $timezone): array
    {
        return [
            'id' => $post->id,
            'channel_id' => $post->channel_id,
            'external_id' => $post->external_id,
            'published_at' => $this->time($post->published_at, $timezone),
            'kind' => $post->kind,
            'media_type' => $post->media_type,
            'text' => $post->text === null ? null : Str::limit($post->text, self::TEXT),
            'permalink' => $post->permalink,
            'made_with_zenister' => $post->post_target_id !== null,
            'metrics' => [
                'impressions' => $post->impressions,
                'engagement' => $post->engagement,
                'likes' => $post->likes,
                'comments' => $post->comments,
                'shares' => $post->shares,
                'engagement_rate' => $post->impressions && $post->engagement !== null ? round($post->engagement / $post->impressions * 100, 2) : null,
            ],
            'metrics_synced_at' => $post->metrics_synced_at?->setTimezone($timezone)->toIso8601String(),
        ];
    }

    private function lengthGroup(int $length): string
    {
        foreach (self::LENGTHS as $upTo => $label) {
            if ($length <= $upTo) {
                return $label;
            }
        }

        return '351+';
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private function median(array $values): ?float
    {
        $values = array_values(array_map('intval', $values));

        if ($values === []) {
            return null;
        }

        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? (float) $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    private function time(mixed $value, string $timezone): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->setTimezone($timezone)->toIso8601String();
    }
}
