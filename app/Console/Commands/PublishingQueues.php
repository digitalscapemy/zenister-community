<?php

namespace App\Console\Commands;

use App\Connectors\ConnectorCatalog;
use App\Posts\PublishingPolicy;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('publishing:queues')]
#[Description('Print, comma separated, every queue a general worker listens on: one publish queue per platform first, then the shared queues')]
class PublishingQueues extends Command
{
    /**
     * Read by docker/entrypoint.sh for the worker's --queue option, so a
     * platform added to the catalog is picked up without touching the worker.
     */
    public function handle(ConnectorCatalog $catalog): int
    {
        $this->line(implode(',', PublishingPolicy::workerQueues($catalog->platforms())));

        return self::SUCCESS;
    }
}
