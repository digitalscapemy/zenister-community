<?php

namespace App\Console\Commands;

use App\Enums\ChannelStatus;
use App\Jobs\CheckChannelHealthJob;
use App\Models\Channel;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('channels:check-health {--limit=200 : Most channels to queue in one run} {--older-than=24 : Hours since the last check}')]
#[Description('Queue a health check for channels that have not been checked for a day')]
class CheckChannelsHealth extends Command
{
    /**
     * Runs hourly (routes/console.php), so checks spread over the day.
     */
    public function handle(): int
    {
        $before = now()->subHours((int) $this->option('older-than'));

        $due = Channel::query()
            ->whereIn('status', [ChannelStatus::Active->value, ChannelStatus::Paused->value])
            ->where(fn ($query) => $query->whereNull('last_health_check_at')->orWhere('last_health_check_at', '<=', $before))
            ->orderBy('last_health_check_at')
            ->limit((int) $this->option('limit'))
            ->pluck('id');

        foreach ($due as $channelId) {
            CheckChannelHealthJob::dispatch($channelId);
        }

        $this->info("Queued {$due->count()} health check(s).");

        return self::SUCCESS;
    }
}
