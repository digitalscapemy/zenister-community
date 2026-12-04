<?php

namespace App\Posts;

use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Models\Post;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The Plan screen's two reads: the list (filters, search, cursor
 * pagination) and the calendar (everything between two days). Always inside
 * one workspace; days are days in the workspace's timezone.
 *
 * Filters (all optional):
 *   status   list of draft | scheduled | published | failed | held. The
 *            chips of the product spec section 3.1: "scheduled" includes
 *            posts being published, "failed" and "published" both include
 *            partly failed posts, "held" = a channel is making a target wait.
 *   channel  list of channel IDs: posts that go to any of them
 *   author   user ID
 *   q        text in the caption (or a channel's own caption)
 *   from, to days (YYYY-MM-DD), both inclusive, in `timezone`
 *   undated  with a date range: also drafts that have no time yet
 */
class PostQuery
{
    public const STATUSES = ['draft', 'scheduled', 'published', 'failed', 'held'];

    public const CALENDAR_LIMIT = 1000;

    /**
     * @param  array<string, mixed>  $filters
     * @return CursorPaginator<int, Post>
     */
    public function list(Team $team, array $filters, int $limit = 30, string $order = 'desc', ?string $cursor = null): CursorPaginator
    {
        $order = $order === 'asc' ? 'asc' : 'desc';

        return $this->filtered($team, $filters)
            ->with(['targets.channel', 'media', 'author'])
            ->orderBy('sort_at', $order)
            ->orderBy('id', $order)
            ->cursorPaginate(perPage: min(max($limit, 1), 100), cursor: $cursor);
    }

    /**
     * How many posts each status chip would show, with the other filters applied.
     *
     * @param  array<string, mixed>  $filters
     * @return array{all: int, draft: int, scheduled: int, published: int, failed: int, held: int}
     */
    public function counts(Team $team, array $filters): array
    {
        unset($filters['status']);

        $counts = ['all' => $this->filtered($team, $filters)->count()];

        foreach (self::STATUSES as $status) {
            $counts[$status] = $this->filtered($team, [...$filters, 'status' => [$status]])->count();
        }

        return $counts;
    }

    /**
     * Posts whose time (planned, else published) falls on a day from
     * `$from` to `$to`, oldest first. Drafts without a time are not on a calendar.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, Post>
     */
    public function calendar(Team $team, string $from, string $to, string $timezone, array $filters = []): Collection
    {
        return $this->filtered($team, [...$filters, 'from' => $from, 'to' => $to, 'timezone' => $timezone, 'undated' => false])
            ->with(['targets.channel', 'media', 'author'])
            ->orderBy('sort_at')
            ->orderBy('id')
            ->limit(self::CALENDAR_LIMIT + 1)
            ->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Post>
     */
    private function filtered(Team $team, array $filters): Builder
    {
        // Posts made with a test API key are only seen through the API, by test keys.
        $query = Post::query()->where('team_id', $team->id)->where('livemode', true);

        $statuses = array_values(array_intersect(self::STATUSES, (array) ($filters['status'] ?? [])));

        if ($statuses !== []) {
            $query->where(function (Builder $query) use ($statuses) {
                foreach ($statuses as $status) {
                    match ($status) {
                        'draft' => $query->orWhere('status', PostStatus::Draft->value),
                        'scheduled' => $query->orWhereIn('status', [PostStatus::Scheduled->value, PostStatus::Publishing->value]),
                        'published' => $query->orWhereIn('status', [PostStatus::Published->value, PostStatus::Partial->value]),
                        'failed' => $query->orWhereIn('status', [PostStatus::Failed->value, PostStatus::Partial->value]),
                        default => $query->orWhereHas('targets', fn (Builder $targets) => $targets
                            ->where('status', PostTargetStatus::Scheduled->value)
                            ->whereNotNull('hold_reason')),
                    };
                }
            });
        }

        $channels = array_values(array_filter((array) ($filters['channel'] ?? []), 'is_string'));

        if ($channels !== []) {
            $query->whereHas('targets', fn (Builder $targets) => $targets->whereIn('channel_id', $channels));
        }

        if (is_numeric($filters['author'] ?? null)) {
            $query->where('author_id', (int) $filters['author']);
        }

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search)).'%';

            $query->where(fn (Builder $query) => $query
                ->whereRaw("lower(body) like ? escape '\\'", [$like])
                ->orWhereHas('targets', fn (Builder $targets) => $targets->whereRaw("lower(body_override) like ? escape '\\'", [$like])));
        }

        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;

        if (is_string($from) || is_string($to)) {
            $timezone = ScheduleTime::isZone((string) ($filters['timezone'] ?? '')) ? (string) $filters['timezone'] : ScheduleTime::zone($team);

            $start = is_string($from) ? ScheduleTime::startOfDay($from, $timezone) : null;
            $end = is_string($to) ? CarbonImmutable::parse($to, $timezone)->addDay()->startOfDay()->utc() : null;

            $query->where(function (Builder $query) use ($start, $end, $filters) {
                $query->where(function (Builder $dated) use ($start, $end) {
                    $dated->where(fn (Builder $has) => $has->whereNotNull('scheduled_at')->orWhereNotNull('published_at'))
                        ->when($start !== null, fn (Builder $dated) => $dated->where('sort_at', '>=', $start))
                        ->when($end !== null, fn (Builder $dated) => $dated->where('sort_at', '<', $end));
                });

                if ($filters['undated'] ?? false) {
                    $query->orWhere(fn (Builder $undated) => $undated->whereNull('scheduled_at')->whereNull('published_at'));
                }
            });
        }

        return $query;
    }
}
