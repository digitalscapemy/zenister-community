<?php

namespace App\Actions\Inbox;

use App\Connectors\Inbox\InboxKind;
use App\Inbox\ThreadQueries;
use App\Inbox\ThreadStatus;
use App\Models\InboxThread;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The thread list of the inbox: one list for the four kinds, newest
 * message first, with the filters of the product spec section 3.4.
 *
 * Kept free of HTTP so the API (`GET /threads`) and MCP (`list_threads`)
 * can call it later.
 */
class ListThreads
{
    public const PAGE_SIZE = 30;

    /**
     * @param  array{kind?: string|null, status?: string|null, channel?: string|null, assignee?: string|null, unread?: bool, q?: string|null, before?: string|null, limit?: int}  $filters
     *                                                                                                                                                                                      `status`: "open" (the default; snoozed conversations are left out), "snoozed" or "done". `assignee`: "me", "none" or a member's user ID. `before`: the cursor of the page before.
     * @return array{threads: Collection<int, InboxThread>, next: string|null}
     */
    public function handle(Team $team, User $viewer, array $filters = []): array
    {
        $limit = max(1, min(100, (int) ($filters['limit'] ?? self::PAGE_SIZE)));

        $query = $this->query($team, $viewer, $filters);

        $cursor = self::decodeCursor($filters['before'] ?? null);

        if ($cursor !== null) {
            [$at, $id] = $cursor;

            $query->where(fn (Builder $query) => $query
                ->where('last_message_at', '<', $at)
                ->orWhere(fn (Builder $query) => $query->where('last_message_at', $at)->where('id', '<', $id)));
        }

        $threads = $query
            ->with(['channel', 'assignee'])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $more = $threads->count() > $limit;
        $threads = $threads->take($limit)->values();
        $last = $threads->last();

        return [
            'threads' => $threads,
            'next' => $more && $last !== null ? base64_encode($last->last_message_at->toIso8601ZuluString('microsecond').'|'.$last->id) : null,
        ];
    }

    /**
     * How many conversations are open, how many of those are unread or
     * the viewer's, and how many are snoozed.
     *
     * @return array{open: int, unread: int, mine: int, snoozed: int}
     */
    public function counts(Team $team, User $viewer): array
    {
        $open = ThreadQueries::open(InboxThread::query()->where('team_id', $team->id));

        return [
            'open' => (clone $open)->count(),
            'unread' => ThreadQueries::unread(clone $open)->count(),
            'mine' => (clone $open)->where('assignee_id', $viewer->id)->count(),
            'snoozed' => ThreadQueries::snoozed(InboxThread::query()->where('team_id', $team->id))->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<InboxThread>
     */
    private function query(Team $team, User $viewer, array $filters): Builder
    {
        $query = InboxThread::query()->where('team_id', $team->id);

        match ((string) ($filters['status'] ?? '')) {
            ThreadQueries::DONE => $query->where('status', ThreadStatus::Done->value),
            ThreadQueries::SNOOZED => ThreadQueries::snoozed($query),
            default => ThreadQueries::open($query),
        };

        $kind = InboxKind::tryFrom((string) ($filters['kind'] ?? ''));

        if ($kind !== null) {
            $query->where('kind', $kind->value);
        }

        $channel = $filters['channel'] ?? null;

        if (is_string($channel) && preg_match('/^[0-9a-f-]{36}$/i', $channel) === 1) {
            $query->where('channel_id', $channel);
        }

        $assignee = $filters['assignee'] ?? null;

        if ($assignee === 'me') {
            $query->where('assignee_id', $viewer->id);
        } elseif ($assignee === 'none') {
            $query->whereNull('assignee_id');
        } elseif (is_string($assignee) && ctype_digit($assignee)) {
            $query->where('assignee_id', (int) $assignee);
        }

        if (! empty($filters['unread'])) {
            ThreadQueries::unread($query);
        }

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $like = '%'.addcslashes(mb_strtolower(mb_substr($search, 0, 100)), '\\%_').'%';

            $query->where(fn (Builder $query) => $query
                ->whereRaw("participant_search LIKE ? ESCAPE '\\'", [$like])
                ->orWhereRaw("LOWER(last_message_preview) LIKE ? ESCAPE '\\'", [$like])
                ->orWhereHas('messages', fn (Builder $messages) => $messages->whereRaw("LOWER(body) LIKE ? ESCAPE '\\'", [$like])));
        }

        return $query;
    }

    /**
     * @return array{0: CarbonImmutable, 1: string}|null
     */
    private static function decodeCursor(mixed $cursor): ?array
    {
        if (! is_string($cursor) || $cursor === '') {
            return null;
        }

        $parts = explode('|', (string) base64_decode($cursor, true), 2);

        if (count($parts) !== 2 || preg_match('/^[0-9a-f-]{36}$/i', $parts[1]) !== 1) {
            return null;
        }

        try {
            return [CarbonImmutable::parse($parts[0]), $parts[1]];
        } catch (\Throwable) {
            return null;
        }
    }
}
