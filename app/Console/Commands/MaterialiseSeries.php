<?php

namespace App\Console\Commands;

use App\Actions\Series\MaterialiseSeries as Materialise;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('series:materialise')]
#[Description('Write the upcoming occurrences of every repeating post, a rolling window ahead')]
class MaterialiseSeries extends Command
{
    /**
     * Runs every hour (routes/console.php). Safe to run more than once, at
     * any moment: an occurrence is written exactly once.
     */
    public function handle(Materialise $materialise): int
    {
        $created = $materialise->all();

        $this->info("Wrote {$created} occurrence(s).");

        return self::SUCCESS;
    }
}
