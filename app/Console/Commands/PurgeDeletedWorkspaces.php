<?php

namespace App\Console\Commands;

use App\Jobs\PurgeWorkspace;
use App\Models\Team;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The safety net of workspace deletion: a deleted workspace is purged by a
 * queued job (App\Jobs\PurgeWorkspace); if that job was lost or gave up,
 * the workspace's data would stay for ever. This queues it again.
 */
#[Signature('workspaces:purge-deleted {--now : Do not wait an hour after the deletion}')]
#[Description('Queue the purge of deleted workspaces whose data is still there')]
class PurgeDeletedWorkspaces extends Command
{
    public function handle(): int
    {
        $before = $this->option('now') ? now() : now()->subHour();
        $queued = 0;

        Team::onlyTrashed()
            ->where('deleted_at', '<=', $before)
            ->select('id')
            ->chunkById(200, function ($teams) use (&$queued) {
                foreach ($teams as $team) {
                    PurgeWorkspace::dispatch($team->id);
                    $queued++;
                }
            });

        $this->components->info("Queued the purge of {$queued} deleted workspaces.");

        return self::SUCCESS;
    }
}
