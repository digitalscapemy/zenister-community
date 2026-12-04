<?php

namespace App\Console\Commands;

use App\Actions\Batch\ResumeStalledBatches;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('batches:resume')]
#[Description('Carry on the batch scheduling runs whose job was lost or died')]
class ResumeBatches extends Command
{
    /**
     * Runs every two minutes (routes/console.php). The safety net under
     * the queue for Batch mode: a run that stopped moving gets a new job,
     * so nobody has to press "Carry on scheduling". Safe to run at any
     * moment and next to the jobs themselves: a row becomes one post, once.
     */
    public function handle(ResumeStalledBatches $resume): int
    {
        $resumed = $resume->handle();

        $this->info("Carried on {$resumed} batch run(s).");

        return self::SUCCESS;
    }
}
