<?php

namespace App\Console\Commands;

use App\Actions\Inbox\QueueInboxSyncs;
use App\Models\InboxMessage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('inbox:sync {--channel= : Only this channel (ID)} {--force : Queue every pull, due or not}')]
#[Description('Queue the inbox pulls that are due, and give up on replies whose job was lost')]
class SyncInbox extends Command
{
    /**
     * Runs every minute (routes/console.php). Each channel is pulled as
     * often as its connector asks; this only looks at what is due.
     */
    public function handle(QueueInboxSyncs $queue): int
    {
        $channel = $this->option('channel');

        $queued = $queue->handle(force: (bool) $this->option('force'), channelId: is_string($channel) && $channel !== '' ? $channel : null);

        // A reply that never left "sending": its job died. Nobody can say whether the platform got it.
        $lost = InboxMessage::query()
            ->where('delivery_status', InboxMessage::PENDING)
            ->where('created_at', '<', now()->subMinutes(max(2, (int) config('inbox.reply_timeout_minutes', 10))))
            ->update([
                'delivery_status' => InboxMessage::FAILED,
                'error_class' => 'transient',
                'error_code' => 'outcome_unknown',
                'error_message' => 'Zenister could not confirm that this reply was sent. Check the conversation on the platform before trying again.',
            ]);

        $this->info("Queued {$queued} inbox pull(s).".($lost > 0 ? " Marked {$lost} lost reply(ies) as failed." : ''));

        return self::SUCCESS;
    }
}
