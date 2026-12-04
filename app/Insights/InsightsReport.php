<?php

namespace App\Insights;

use App\Connectors\ConnectorCatalog;
use App\Connectors\Manifest\MetricsProfile;
use App\Enums\PostTargetStatus;
use App\Models\Channel;
use App\Models\InsightsSyncState;
use App\Models\PostTarget;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reads the stored snapshots into what the Insights screen, the CSV export
 * and (later) the API and MCP tools show. Never calls a platform.
 *
 * Rules kept everywhere:
 *   - a metric nobody reported is null, and null is left out of a sum
 *     instead of counting as 0;
 *   - impressions, reach, engagement and clicks add up over days;
 *     followers is a level: the last known value in the period;
 *   - a channel that was disconnected and connected again is one channel:
 *     the old row's history is shown under the live one;
 *   - the period before is only compared with while all of its days are
 *     still stored (see InsightsHistory::keptSince()): a sum over days
 *     that were pruned would look like a real, smaller number.
 */
class InsightsReport
{
    /** What the posts table can be ordered by. */
    public const SORTS = ['published_at', 'impressions', 'reach', 'engagement', 'clicks'];

    private const EMPTY = ['impressions' => null, 'reach' => null, 'engagement' => null, 'clicks' => null, 'followers' => null];

    /** @var array<string, array{channels: array<string, array<string, array<string, int|null>>>, posts: array<string, array<string, int>>, synced: array<string, string>}> */
    private array $loaded = [];

    /** @var array<string, array{rows: Collection<int, array<string, mixed>>, truncated: bool}> */
    private array $published = [];

    public function __construct(
        private MetricsSources $sources,
        private ConnectorCatalog $catalog,
        private InsightsHistory $history,
    ) {}

    /**
     * The workspace's channels as Insights sees them: the connected ones,
     * plus disconnected ones that still have history of their own.
     *
     * @return list<array<string, mixed>>
     */
    public function channels(Team $team): array
    {
        $all = Channel::query()->where('team_id', $team->id)->orderBy('position')->orderBy('created_at')->get();
        $alias = $this->alias($all);
        // The first day each channel has numbers for.
        $withHistory = DB::table('channel_metrics_daily')->where('team_id', $team->id)->groupBy('channel_id')->selectRaw('channel_id, min(day) as first_day')->pluck('first_day', 'channel_id');
        $firstDay = [];

        foreach ($withHistory as $channelId => $day) {
            $owner = $alias[$channelId] ?? $channelId;
            $day = substr((string) $day, 0, 10);
            $firstDay[$owner] = min($firstDay[$owner] ?? $day, $day);
        }
        $states = InsightsSyncState::query()->where('team_id', $team->id)->get()->keyBy('channel_id');

        $channels = [];

        foreach ($all as $channel) {
            $connected = $channel->disconnected_at === null;

            if (isset($alias[$channel->id]) || (! $connected && ! $withHistory->has($channel->id))) {
                continue;
            }

            $profile = $this->sources->profile($channel->platform);
            $state = $states->get($channel->id);
            [$status, $message] = $this->status($channel, $state);

            $channels[] = [
                'id' => $channel->id,
                'name' => $channel->name,
                'handle' => $channel->handle,
                'platform' => $channel->platform,
                'avatar_url' => $channel->avatar_url,
                'connected' => $connected,
                'status' => $status,
                'message' => $message,
                'synced_at' => $state?->last_synced_at?->toIso8601String(),
                'reported' => $profile?->toArray()['reported'] ?? [],
                'notes' => $profile === null ? [] : $profile->notes,
                // 0 = the platform keeps no daily history: the numbers start with the first sync.
                'history_days' => $profile === null ? 0 : $profile->historyDays,
                'first_day' => $firstDay[$channel->id] ?? null,
            ];
        }

        return $channels;
    }

    /**
     * Totals, the previous period, and one row per day, for the given
     * channels (null = all of them).
     *
     * @param  list<string>|null  $channelIds
     * @return array<string, mixed>
     */
    public function summary(Team $team, DateRange $range, ?array $channelIds = null): array
    {
        $data = $this->load($team, $range);
        $only = $channelIds === null ? null : array_flip($channelIds);
        $previous = $range->previous();
        $comparable = $this->comparable($previous);

        $totals = $before = self::EMPTY;
        $followerChange = null;
        $posts = $postsBefore = 0;
        $syncedAt = null;

        $selected = [];

        foreach ($data['channels'] as $channelId => $days) {
            if ($only !== null && ! isset($only[$channelId])) {
                continue;
            }

            $selected[$channelId] = $days;
            $row = $this->channelRow($days, $data['posts'][$channelId] ?? [], $range, $previous, $comparable);

            foreach (MetricsProfile::UNIFORM as $metric) {
                $totals[$metric] = self::add($totals[$metric], $row['totals'][$metric]);
                $before[$metric] = self::add($before[$metric], $row['previous'][$metric]);
            }

            $followerChange = self::add($followerChange, $row['follower_change']);
        }

        foreach ($data['posts'] as $channelId => $perDay) {
            if ($only !== null && ! isset($only[$channelId])) {
                continue;
            }

            foreach ($perDay as $day => $count) {
                if ($range->contains($day)) {
                    $posts += $count;
                } elseif ($previous->contains($day)) {
                    $postsBefore += $count;
                }
            }
        }

        foreach ($data['synced'] as $channelId => $at) {
            if (($only === null || isset($only[$channelId])) && ($syncedAt === null || $at > $syncedAt)) {
                $syncedAt = $at;
            }
        }

        return [
            'totals' => $totals,
            'previous' => $before,
            'follower_change' => $followerChange,
            'posts_published' => $posts,
            'previous_posts_published' => $postsBefore,
            // false = the period before reaches past what is still stored: nothing is summed for `previous`.
            'comparable' => $comparable,
            'daily' => $this->daily($selected, $data['posts'], $only, $range),
            'synced_at' => $syncedAt,
        ];
    }

    /**
     * One row per channel: its totals, the previous period and how its
     * followers moved.
     *
     * @return list<array<string, mixed>>
     */
    public function channelRows(Team $team, DateRange $range): array
    {
        $data = $this->load($team, $range);
        $previous = $range->previous();
        $comparable = $this->comparable($previous);
        $rows = [];

        foreach (array_unique([...array_keys($data['channels']), ...array_keys($data['posts'])]) as $channelId) {
            $rows[] = ['channel_id' => $channelId, ...$this->channelRow($data['channels'][$channelId] ?? [], $data['posts'][$channelId] ?? [], $range, $previous, $comparable)];
        }

        return $rows;
    }

    /**
     * Followers per channel and day, for the growth charts. A day the
     * channel was not read is null, not a repeat of the day before.
     * Channels that never reported followers in the range are left out.
     *
     * @return list<array{channel_id: string, first: int, last: int, change: int, points: list<array{date: string, followers: int|null}>}>
     */
    public function followerSeries(Team $team, DateRange $range): array
    {
        $data = $this->load($team, $range);
        $series = [];

        foreach ($data['channels'] as $channelId => $days) {
            $points = [];
            $first = $last = null;

            foreach ($range->keys() as $day) {
                $value = $days[$day]['followers'] ?? null;
                $points[] = ['date' => $day, 'followers' => $value];

                if ($value !== null) {
                    $first ??= $value;
                    $last = $value;
                }
            }

            if ($first !== null && $last !== null) {
                $series[] = ['channel_id' => (string) $channelId, 'first' => $first, 'last' => $last, 'change' => $last - $first, 'points' => $points];
            }
        }

        return $series;
    }

    /**
     * One published post with its numbers day by day: the totals since it
     * went out, as they stood on each day. Null when the workspace has no
     * such published post.
     *
     * @param  string|null  $earliest  The first day (`Y-m-d`) the plan lets the workspace look at.
     * @return array<string, mixed>|null
     */
    public function post(Team $team, string $targetId, ?string $earliest = null): ?array
    {
        if (! Str::isUuid($targetId)) {
            return null;
        }

        $target = PostTarget::query()
            ->where('team_id', $team->id)
            ->where('status', PostTargetStatus::Published->value)
            ->whereNull('removed_at')
            ->whereHas('post', fn ($query) => $query->where('livemode', true))
            ->with('post:id,body')
            ->find($targetId);

        if ($target === null) {
            return null;
        }

        $alias = $this->alias(Channel::query()->where('team_id', $team->id)->get(['id', 'platform', 'external_id', 'disconnected_at']));

        $daily = DB::table('post_metrics_daily')
            ->where('post_target_id', $target->id)
            ->where('team_id', $team->id)
            ->when($earliest !== null, fn ($query) => $query->where('day', '>=', $earliest))
            ->orderBy('day')
            ->get(['day', 'impressions', 'reach', 'engagement', 'clicks', 'video_views'])
            ->map(fn (object $row): array => [
                'date' => substr((string) $row->day, 0, 10),
                'impressions' => self::number($row->impressions),
                'reach' => self::number($row->reach),
                'engagement' => self::number($row->engagement),
                'clicks' => self::number($row->clicks),
                'video_views' => self::number($row->video_views),
            ])
            ->all();

        return [...$this->postRow($target, $alias), 'daily' => array_values($daily)];
    }

    /**
     * Published posts of the period with their newest numbers.
     *
     * @param  list<string>|null  $channelIds
     * @return array{data: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public function posts(Team $team, DateRange $range, ?array $channelIds = null, string $sort = 'published_at', ?string $search = null, int $limit = 50): array
    {
        $key = "{$team->id}:{$range->fromKey()}:{$range->toKey()}:{$range->timezone()}:".implode(',', $channelIds ?? ['*']);

        ['rows' => $rows, 'truncated' => $truncated] = $this->published[$key] ??= $this->publishedPosts($team, $range, $channelIds);

        $needle = $search === null ? '' : mb_strtolower(trim($search));

        if ($needle !== '') {
            $rows = $rows->filter(fn (array $row) => str_contains(mb_strtolower($row['text']), $needle));
        }

        if ($sort !== 'published_at' && in_array($sort, self::SORTS, true)) {
            // Highest first; posts without the number go last, newest first among equals.
            $rows = $rows->sort(fn (array $a, array $b) => [$b['metrics'][$sort] ?? -1, $b['published_at']] <=> [$a['metrics'][$sort] ?? -1, $a['published_at']]);
        }

        return [
            'data' => array_values($rows->take($limit)->all()),
            'total' => $rows->count(),
            'truncated' => $truncated,
        ];
    }

    /**
     * @param  list<string>|null  $channelIds
     * @return array{rows: Collection<int, array<string, mixed>>, truncated: bool}
     */
    private function publishedPosts(Team $team, DateRange $range, ?array $channelIds): array
    {
        $alias = $this->alias(Channel::query()->where('team_id', $team->id)->get(['id', 'platform', 'external_id', 'disconnected_at']));
        $max = InsightsPolicy::maxReportPosts();

        if ($channelIds !== null) {
            // A channel stands for the disconnected rows it replaced.
            $channelIds = [...$channelIds, ...array_keys(array_intersect($alias, $channelIds))];
        }

        $targets = PostTarget::query()
            ->where('team_id', $team->id)
            ->where('status', PostTargetStatus::Published->value)
            ->whereNull('removed_at')
            ->where('published_at', '>=', $range->startsAt())
            ->where('published_at', '<', $range->endsBefore())
            ->whereHas('post', fn ($query) => $query->where('livemode', true))
            ->when($channelIds !== null, fn ($query) => $query->whereIn('channel_id', $channelIds ?? []))
            ->with('post:id,body')
            ->orderByDesc('published_at')
            ->limit($max + 1)
            ->get();

        $rows = $targets->take($max)->map(fn (PostTarget $target): array => $this->postRow($target, $alias));

        /** @var Collection<int, array<string, mixed>> $rows */
        $rows = $rows->values();

        return ['rows' => $rows, 'truncated' => $targets->count() > $max];
    }

    /**
     * A published target as the posts table shows it.
     *
     * @param  array<string, string>  $alias
     * @return array<string, mixed>
     */
    private function postRow(PostTarget $target, array $alias): array
    {
        $latest = json_decode((string) $target->getAttribute('metrics_latest'), true);
        $latest = is_array($latest) ? $latest : [];
        $syncedAt = $target->getAttribute('metrics_synced_at');

        return [
            'id' => $target->id,
            'post_id' => $target->post_id,
            'channel_id' => $alias[$target->channel_id] ?? $target->channel_id,
            'platform' => $target->platform,
            'text' => Str::limit(trim((string) preg_replace('/\s+/', ' ', (string) ($target->body_override ?? $target->post->body ?? ''))), 180),
            'permalink' => $target->external_url,
            'published_at' => $target->published_at?->toIso8601String(),
            'synced_at' => $syncedAt === null ? null : CarbonImmutable::parse((string) $syncedAt)->toIso8601String(),
            'metrics' => [
                'impressions' => self::number($latest['impressions'] ?? null),
                'reach' => self::number($latest['reach'] ?? null),
                'engagement' => self::number($latest['engagement'] ?? null),
                'clicks' => self::number($latest['clicks'] ?? null),
                'video_views' => self::number($latest['video_views'] ?? null),
            ],
            'breakdown' => is_array($latest['breakdown'] ?? null) ? $latest['breakdown'] : [],
        ];
    }

    /**
     * Whether every day of the period before is still stored.
     */
    private function comparable(DateRange $previous): bool
    {
        $kept = $this->history->keptSince();

        return $kept === null || $previous->fromKey() >= $kept;
    }

    /**
     * Disconnected channel ID => the live channel of the same account.
     *
     * @param  Collection<int, Channel>  $channels
     * @return array<string, string>
     */
    public function alias(Collection $channels): array
    {
        $live = [];

        foreach ($channels as $channel) {
            if ($channel->disconnected_at === null) {
                $live["{$channel->platform}\n{$channel->external_id}"] = $channel->id;
            }
        }

        $alias = [];

        foreach ($channels as $channel) {
            $target = $live["{$channel->platform}\n{$channel->external_id}"] ?? null;

            if ($channel->disconnected_at !== null && $target !== null) {
                $alias[$channel->id] = $target;
            }
        }

        return $alias;
    }

    /**
     * The snapshots of this period and the one before, per channel and
     * day, and the posts published per channel and day.
     *
     * @return array{channels: array<string, array<string, array<string, int|null>>>, posts: array<string, array<string, int>>, synced: array<string, string>}
     */
    private function load(Team $team, DateRange $range): array
    {
        $key = "{$team->id}:{$range->fromKey()}:{$range->toKey()}:{$range->timezone()}";

        return $this->loaded[$key] ??= $this->read($team, $range);
    }

    /**
     * @return array{channels: array<string, array<string, array<string, int|null>>>, posts: array<string, array<string, int>>, synced: array<string, string>}
     */
    private function read(Team $team, DateRange $range): array
    {
        $previous = $range->previous();
        $alias = $this->alias(Channel::query()->where('team_id', $team->id)->get(['id', 'platform', 'external_id', 'disconnected_at']));
        $channels = $synced = [];

        $rows = DB::table('channel_metrics_daily')
            ->where('team_id', $team->id)
            ->whereBetween('day', [$previous->fromKey(), $range->toKey()])
            ->orderBy('day')
            ->get(['channel_id', 'day', 'followers', 'impressions', 'reach', 'engagement', 'clicks', 'synced_at']);

        foreach ($rows as $row) {
            $channelId = $alias[$row->channel_id] ?? $row->channel_id;
            $day = substr((string) $row->day, 0, 10);

            // On a day both rows have numbers, the live channel's own row wins.
            if ($channelId !== $row->channel_id && isset($channels[$channelId][$day])) {
                continue;
            }

            $channels[$channelId][$day] = [
                'impressions' => self::number($row->impressions),
                'reach' => self::number($row->reach),
                'engagement' => self::number($row->engagement),
                'clicks' => self::number($row->clicks),
                'followers' => self::number($row->followers),
            ];

            $at = CarbonImmutable::parse((string) $row->synced_at, 'UTC')->toIso8601String();
            $synced[$channelId] = max($synced[$channelId] ?? '', $at);
        }

        $posts = [];

        PostTarget::query()
            ->where('team_id', $team->id)
            ->where('status', PostTargetStatus::Published->value)
            ->whereNull('removed_at')
            ->where('published_at', '>=', $previous->startsAt())
            ->where('published_at', '<', $range->endsBefore())
            ->whereHas('post', fn ($query) => $query->where('livemode', true))
            ->toBase()
            ->get(['channel_id', 'published_at'])
            ->each(function (object $target) use (&$posts, $alias, $range): void {
                $channelId = $alias[$target->channel_id] ?? $target->channel_id;
                $day = CarbonImmutable::parse((string) $target->published_at, 'UTC')->setTimezone($range->timezone())->format('Y-m-d');

                $posts[$channelId][$day] = ($posts[$channelId][$day] ?? 0) + 1;
            });

        return ['channels' => $channels, 'posts' => $posts, 'synced' => $synced];
    }

    /**
     * @param  array<string, array<string, int|null>>  $days
     * @param  array<string, int>  $posts
     * @return array{totals: array<string, int|null>, previous: array<string, int|null>, follower_change: int|null, posts: int, engagement_rate: float|null}
     */
    private function channelRow(array $days, array $posts, DateRange $range, DateRange $previous, bool $comparable = true): array
    {
        $totals = $before = self::EMPTY;
        $firstFollowers = null;

        foreach ($days as $day => $values) {
            $current = $range->contains($day);

            if (! $current && ! $previous->contains($day)) {
                continue;
            }

            foreach (MetricsProfile::FLOWS as $metric) {
                if ($current) {
                    $totals[$metric] = self::add($totals[$metric], $values[$metric]);
                } elseif ($comparable) {
                    $before[$metric] = self::add($before[$metric], $values[$metric]);
                }
            }

            // Days come oldest first: the last one seen is the newest.
            if ($values['followers'] !== null) {
                if ($current) {
                    $firstFollowers ??= $values['followers'];
                    $totals['followers'] = $values['followers'];
                } else {
                    $before['followers'] = $values['followers'];
                }
            }
        }

        $baseline = $before['followers'] ?? $firstFollowers;
        $count = 0;

        foreach ($posts as $day => $number) {
            $count += $range->contains($day) ? $number : 0;
        }

        return [
            'totals' => $totals,
            'previous' => $before,
            'follower_change' => $totals['followers'] === null || $baseline === null ? null : $totals['followers'] - $baseline,
            'posts' => $count,
            'engagement_rate' => $totals['engagement'] !== null && ($totals['impressions'] ?? 0) > 0
                ? round($totals['engagement'] / $totals['impressions'], 4)
                : null,
        ];
    }

    /**
     * One row per day of the range. Followers carry forward: a channel
     * that was not read on a day still has the followers it had before.
     *
     * @param  array<string, array<string, array<string, int|null>>>  $channels
     * @param  array<string, array<string, int>>  $posts
     * @param  array<string, int>|null  $only
     * @return list<array<string, mixed>>
     */
    private function daily(array $channels, array $posts, ?array $only, DateRange $range): array
    {
        $rows = [];
        $followers = [];

        // What each channel had on the last day before the range.
        foreach ($channels as $channelId => $days) {
            foreach ($days as $day => $values) {
                if ($day < $range->fromKey() && $values['followers'] !== null) {
                    $followers[$channelId] = $values['followers'];
                }
            }
        }

        foreach ($range->keys() as $day) {
            $row = ['date' => $day, ...self::EMPTY, 'posts' => 0];

            foreach ($channels as $channelId => $days) {
                $values = $days[$day] ?? null;

                if ($values !== null) {
                    foreach (MetricsProfile::FLOWS as $metric) {
                        $row[$metric] = self::add($row[$metric], $values[$metric]);
                    }

                    $followers[$channelId] = $values['followers'] ?? ($followers[$channelId] ?? null);
                }
            }

            $known = array_filter($followers, fn (?int $value) => $value !== null);
            $row['followers'] = $known === [] ? null : (int) array_sum($known);

            foreach ($posts as $channelId => $perDay) {
                if ($only === null || isset($only[$channelId])) {
                    $row['posts'] += $perDay[$day] ?? 0;
                }
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * What to show for a channel besides its numbers.
     *
     * @return array{0: string, 1: string|null}
     */
    private function status(Channel $channel, ?InsightsSyncState $state): array
    {
        $platform = $this->catalog->get($channel->platform)->name ?? Str::headline($channel->platform);
        $availability = $this->sources->availability($channel);

        if ($availability === MetricsSources::READY && $state !== null && in_array($state->status, [InsightsSyncState::MISSING_SCOPE, InsightsSyncState::RECONNECT], true)) {
            // The platform itself said so, whatever the stored grant claims.
            $availability = $state->status;
        }

        return match ($availability) {
            MetricsSources::UNSUPPORTED => ['unsupported', $this->sources->has($channel->platform)
                ? "{$platform} does not report numbers for this kind of account."
                : "{$platform} does not report insights."],
            MetricsSources::DISABLED => ['disabled', "Insights are switched off for {$platform}."],
            MetricsSources::NOT_IN_PLAN => ['disabled', "{$platform} is not part of your plan, so its numbers are not updated. Its history is kept."],
            MetricsSources::DISCONNECTED => ['disconnected', 'No longer connected. Its history is kept.'],
            MetricsSources::MISSING_SCOPE => ['missing_scope', 'Reconnect to enable insights: this channel was connected without the permission to read its numbers.'],
            MetricsSources::RECONNECT => ['reconnect', 'Reconnect this channel to keep its numbers up to date.'],
            default => match ($state?->status) {
                InsightsSyncState::OK => ['ready', null],
                InsightsSyncState::FAILED => ['failed', $state->last_error],
                InsightsSyncState::RATE_LIMITED => ['waiting', "{$platform} asked us to slow down. The numbers update again shortly."],
                default => ['pending', 'The first sync is on its way.'],
            },
        };
    }

    private static function add(?int $sum, ?int $value): ?int
    {
        return $value === null ? $sum : ($sum ?? 0) + $value;
    }

    private static function number(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
