<?php

namespace App\Jobs\Inbox;

use App\Actions\Inbox\SyncInbox;
use App\Connectors\Inbox\InboxKind;
use App\Models\Channel;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Pull one kind of conversation for one channel. Queued by `inbox:sync`,
 * by "Refresh" on the Inbox screen and by a webhook that says "ask again".
 *
 * Never retried by the queue: SyncInbox plans the next attempt itself.
 */
class SyncInboxJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public int $uniqueFor = 120;

    public function __construct(public string $channelId, public string $kind) {}

    public function uniqueId(): string
    {
        return $this->channelId.':'.$this->kind;
    }

    public function handle(SyncInbox $sync): void
    {
        $channel = Channel::query()->find($this->channelId);
        $kind = InboxKind::tryFrom($this->kind);

        if ($channel !== null && $kind !== null) {
            $sync->handle($channel, $kind);
        }
    }
}
