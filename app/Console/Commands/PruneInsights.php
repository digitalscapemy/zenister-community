<?php

namespace App\Console\Commands;

use App\Insights\InsightsHistory;
use App\Insights\InsightsPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('insights:prune {--dry-run : Count the rows instead of deleting them}')]
#[Description('Delete daily insights rows older than the longest history any plan allows')]
class PruneInsights extends Command
{
    /**
     * Table => how one chunk of a workspace's old rows is picked: by
     * primary key in a subquery, which Postgres and SQLite both accept
     * (neither has DELETE ... LIMIT). Bindings: team, day, chunk size.
     */
    private const TABLES = [
        'channel_metrics_daily' => '(channel_id, day) in (select channel_id, day from channel_metrics_daily where team_id = ? and day < ? limit ?)',
        'post_metrics_daily' => '(post_target_id, day) in (select post_target_id, day from post_metrics_daily where team_id = ? and day < ? limit ?)',
    ];

    /**
     * Runs daily (routes/console.php). Nobody can look further back than
     * the longest `insights.history_days` of any plan or workspace
     * override, so older rows only take space. They go one workspace at a
     * time and a few thousand rows per statement, so no delete holds a
     * lock for long. The newest numbers of a post stay on `post_targets`.
     */
    public function handle(InsightsHistory $history): int
    {
        $days = $history->retentionDays();

        if ($days === null) {
            $this->info('Nothing pruned: a plan keeps insights without limit, or no plan sets insights.history_days yet.');

            return self::SUCCESS;
        }

        $before = CarbonImmutable::now('UTC')->startOfDay()->subDays($days)->format('Y-m-d');
        $dry = (bool) $this->option('dry-run');
        $chunk = InsightsPolicy::pruneChunk();
        $total = 0;

        foreach (self::TABLES as $table => $oldRows) {
            $count = 0;

            DB::table('teams')->select('id')->orderBy('id')->chunkById(500, function ($teams) use ($table, $oldRows, $before, $dry, $chunk, &$count): void {
                foreach ($teams as $team) {
                    $count += $dry
                        ? DB::table($table)->where('team_id', $team->id)->where('day', '<', $before)->count()
                        : $this->delete($table, $oldRows, (int) $team->id, $before, $chunk);
                }
            });

            $this->line("{$table}: {$count} row(s) before {$before}".($dry ? ' would be deleted.' : ' deleted.'));
            $total += $count;
        }

        $this->info(($dry ? 'Would prune ' : 'Pruned ')."{$total} row(s); {$days} days are kept.");

        return self::SUCCESS;
    }

    /**
     * Delete one workspace's old rows, `$chunk` at a time.
     *
     * @param  literal-string  $oldRows
     */
    private function delete(string $table, string $oldRows, int $teamId, string $before, int $chunk): int
    {
        $deleted = 0;

        do {
            $rows = DB::table($table)->whereRaw($oldRows, [$teamId, $before, $chunk])->delete();

            $deleted += $rows;
        } while ($rows >= $chunk);

        return $deleted;
    }
}
