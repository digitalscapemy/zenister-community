<?php

namespace App\Console\Commands;

use App\Actions\Flows\PollSource;
use App\Models\Source;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('flows:poll-sources')]
#[Description('Check the RSS and Atom feeds that are due for new items')]
class PollSources extends Command
{
    /**
     * Runs every five minutes (routes/console.php). Each feed says itself
     * when it is due (`next_poll_at`) and is claimed before it is read, so
     * two schedulers never read the same feed at once.
     */
    public function handle(PollSource $poll): int
    {
        $checked = 0;
        $found = 0;

        $ids = Source::query()
            ->where('next_poll_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<', now()))
            ->orderBy('next_poll_at')
            ->limit((int) config('flows.sources.poll_batch'))
            ->pluck('id');

        foreach ($ids as $id) {
            if (! $poll->claim($id)) {
                continue;
            }

            $source = Source::query()->with('team')->whereKey($id)->first();

            if ($source === null) {
                continue;
            }

            $checked++;
            $found += $poll->handle($source)['triggered'];
        }

        $this->info("Checked {$checked} feed(s), {$found} new item(s).");

        return self::SUCCESS;
    }
}
