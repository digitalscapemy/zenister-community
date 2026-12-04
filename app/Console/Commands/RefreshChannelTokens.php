<?php

namespace App\Console\Commands;

use App\Enums\ChannelStatus;
use App\Jobs\RefreshChannelTokenJob;
use App\Models\Channel;
use App\Models\ChannelCredential;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('channels:refresh-tokens {--limit=500 : Most channels to queue in one run}')]
#[Description('Queue a refresh for every channel token that is close to expiring')]
class RefreshChannelTokens extends Command
{
    /**
     * Runs every five minutes (routes/console.php).
     */
    public function handle(): int
    {
        $live = [ChannelStatus::Active->value, ChannelStatus::Paused->value];

        $due = ChannelCredential::query()
            ->where('refreshable', true)
            ->where('next_refresh_at', '<=', now())
            ->whereHas('channel', fn ($query) => $query->whereIn('status', $live))
            ->orderBy('next_refresh_at')
            ->limit((int) $this->option('limit'))
            ->pluck('channel_id');

        foreach ($due as $channelId) {
            RefreshChannelTokenJob::dispatch($channelId);
        }

        // Tokens that cannot be refreshed: once expired, only the person can fix it.
        $expired = Channel::query()
            ->whereIn('status', $live)
            ->whereHas('credential', fn ($query) => $query
                ->where('refreshable', false)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', now()))
            ->get();

        foreach ($expired as $channel) {
            $channel->markReconnectRequired('token_expired', 'The connection has expired. Reconnect the channel.');
        }

        $this->info("Queued {$due->count()} refresh(es); {$expired->count()} channel(s) now need a reconnect.");

        return self::SUCCESS;
    }
}
