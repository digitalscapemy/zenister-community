<?php

namespace App\Notifications;

use App\Models\Team;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Throwable;

/**
 * The notification panel behind the bell: what a person has been told in
 * the app, newest first.
 *
 * Everything here starts from the person's own notifications (`notifiable`
 * is that user), so nobody can read or mark anyone else's. A notification
 * that belongs to a workspace says which, and only links into it while the
 * person is still a member.
 *
 * Old rows are deleted by `retention:prune` (read ones 90 days after they
 * were read, any after a year; config/retention.php).
 */
class NotificationCentre
{
    public const PER_PAGE = 20;

    /**
     * The number on the bell. Zero when it cannot be read: a badge must
     * never take a page down with it.
     */
    public function unreadCount(?User $user): int
    {
        if ($user === null) {
            return 0;
        }

        try {
            return $user->unreadNotifications()->count();
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * One page, newest first.
     *
     * @param  string|null  $cursor  The `next` of the page before.
     * @return array{data: list<array<string, mixed>>, next: string|null, unread: int}
     */
    public function page(User $user, ?string $cursor = null): array
    {
        $page = $user->notifications()
            ->reorder()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(self::PER_PAGE, ['*'], 'cursor', $cursor);

        $teams = $this->teams($user);

        return [
            'data' => array_values(array_map(
                fn (DatabaseNotification $notification) => $this->present($notification, $teams),
                $page->items(),
            )),
            'next' => $page->nextCursor()?->encode(),
            'unread' => $this->unreadCount($user),
        ];
    }

    /**
     * Mark one of the person's notifications as read. False when it is not theirs (or gone).
     */
    public function markRead(User $user, string $id): bool
    {
        $notification = $user->notifications()->whereKey($id)->first();

        if ($notification === null) {
            return false;
        }

        $notification->markAsRead();

        return true;
    }

    public function markAllRead(User $user): void
    {
        $user->unreadNotifications()->update(['read_at' => now()]);
    }

    /**
     * @param  array<int, array{name: string, slug: string}>  $teams  The person's workspaces by ID.
     * @return array<string, mixed>
     */
    private function present(DatabaseNotification $notification, array $teams): array
    {
        $data = $notification->data;
        $kind = is_string($data['kind'] ?? null) ? $data['kind'] : null;
        $teamId = is_numeric($data['team_id'] ?? null) ? (int) $data['team_id'] : null;
        $workspace = $teamId === null ? null : ($teams[$teamId] ?? null);

        // Rows written before every payload had a title fall back to what they do have.
        $title = $this->text($data['title'] ?? null)
            ?? $this->text($data['message'] ?? null)
            ?? NotificationKind::tryFrom((string) $kind)?->label()
            ?? 'Notification';

        $body = $this->text($data['body'] ?? null) ?? $this->text($data['message'] ?? null);

        return [
            'id' => $notification->id,
            'kind' => $kind ?? 'other',
            'title' => $title,
            'body' => $body === $title ? null : $body,
            // A workspace the person has left is neither named nor linked to.
            'url' => $teamId !== null && $workspace === null ? null : $this->path($data['url'] ?? null),
            'workspace' => $workspace,
            'read' => $notification->read_at !== null,
            'created_at' => $notification->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<int, array{name: string, slug: string}>
     */
    private function teams(User $user): array
    {
        $teams = [];

        foreach ($user->teams()->get() as $team) {
            /** @var Team $team */
            $teams[$team->id] = ['name' => $team->name, 'slug' => $team->slug];
        }

        return $teams;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * The address a notification leads to, as a path on this site. Stored
     * addresses are absolute (they are also used in email); the panel only
     * ever follows a path, so it stays on the host the person is on and
     * can never be sent elsewhere.
     */
    private function path(mixed $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }

        $parts = parse_url($url);

        if ($parts === false) {
            return null;
        }

        $path = '/'.ltrim((string) ($parts['path'] ?? ''), '/');

        if (str_starts_with($path, '//') || str_contains($path, '\\')) {
            return null;
        }

        return $path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}
