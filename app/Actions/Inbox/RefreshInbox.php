<?php

namespace App\Actions\Inbox;

use App\Inbox\InboxRefreshTooSoon;
use App\Models\Channel;
use App\Models\Team;
use Illuminate\Support\Facades\RateLimiter;

/**
 * "Refresh" asked for by an agent (MCP `sync_inbox`) or an API key
 * (`POST /threads/sync`): pull every channel of the workspace, or one of
 * them, now instead of at its turn.
 *
 * Once per workspace every COOLDOWN_SECONDS, whichever of the two asks, so
 * an agent that loops cannot make the platforms throttle the workspace's
 * accounts. The pulls themselves run on the queue: what they bring in is
 * in the inbox a few seconds later.
 */
class RefreshInbox
{
    public const COOLDOWN_SECONDS = 30;

    public function __construct(private QueueInboxSyncs $queue) {}

    /**
     * @param  Channel|null  $channel  Only this channel (one of the workspace's).
     * @return int How many pulls were queued.
     *
     * @throws InboxRefreshTooSoon
     */
    public function handle(Team $team, ?Channel $channel = null): int
    {
        $key = "inbox-refresh:{$team->id}";

        if (RateLimiter::tooManyAttempts($key, 1)) {
            throw new InboxRefreshTooSoon(max(1, RateLimiter::availableIn($key)));
        }

        RateLimiter::hit($key, self::COOLDOWN_SECONDS);

        return $this->queue->handle($team, force: true, channelId: $channel?->id);
    }
}
