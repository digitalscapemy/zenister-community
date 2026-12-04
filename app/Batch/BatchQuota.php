<?php

namespace App\Batch;

use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\BatchRowStatus;
use App\Exceptions\Batch\BatchOverPlanLimit;
use App\Models\BatchImport;
use App\Models\BatchRow;
use App\Models\Team;
use App\Posts\ScheduleTime;
use Carbon\CarbonImmutable;

/**
 * The monthly post allowance, seen from a whole batch: every row uses one
 * post per channel, in the month its day falls in (owner decision 7). This
 * is the check up front; App\Posts\PostQuota still has the last word for
 * every post when it is scheduled.
 */
class BatchQuota
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * What the rows that are ready would use, month by month. Read from
     * the rows as stored, so it is quick enough to show while editing.
     *
     * @return list<array{month: string, needed: int, remaining: int|null, allowed: int|null, over: int}>
     */
    public function estimate(BatchImport $batch): array
    {
        $needed = [];
        $defaults = count($batch->defaultChannelIds());

        $rows = BatchRow::query()
            ->where('batch_import_id', $batch->id)
            ->whereIn('status', [BatchRowStatus::Valid->value, BatchRowStatus::Queued->value])
            ->toBase()
            ->select(['id', 'data'])
            ->orderBy('id')
            ->cursor();

        foreach ($rows as $row) {
            $data = json_decode((string) $row->data, true);
            $date = is_array($data) ? BatchTime::date((string) ($data['date'] ?? '')) : null;

            if ($date === null) {
                continue;
            }

            $month = substr($date, 0, 7).'-01';
            $own = count((array) ($data['channel_ids'] ?? []));

            $needed[$month] = ($needed[$month] ?? 0) + ($own > 0 ? $own : $defaults);
        }

        ksort($needed);

        return $this->months($batch->team, $needed);
    }

    /**
     * Refuse when a month cannot take what the batch needs in it.
     *
     * @param  array<string, int>  $needed  Quota month ("2026-12-01") => posts.
     *
     * @throws BatchOverPlanLimit
     */
    public function ensure(Team $team, array $needed): void
    {
        $over = [];

        foreach ($this->months($team, $needed) as $month) {
            if ($month['over'] > 0) {
                $over[] = [
                    'month' => $month['month'],
                    'needed' => $month['needed'],
                    'remaining' => (int) $month['remaining'],
                    'allowed' => (int) $month['allowed'],
                ];
            }
        }

        if ($over !== []) {
            throw new BatchOverPlanLimit($over);
        }
    }

    /**
     * @param  array<string, int>  $needed
     * @return list<array{month: string, needed: int, remaining: int|null, allowed: int|null, over: int}>
     */
    private function months(Team $team, array $needed): array
    {
        $plan = $this->entitlements->for($team);
        $allowed = $plan->limit(Limit::PostsMonthly);
        $months = [];

        foreach ($needed as $month => $count) {
            $remaining = $plan->remaining(Limit::PostsMonthly, CarbonImmutable::parse($month, ScheduleTime::zone($team)));

            $months[] = [
                'month' => $month,
                'needed' => $count,
                'remaining' => $remaining,
                'allowed' => $allowed,
                'over' => $remaining === null ? 0 : max(0, $count - $remaining),
            ];
        }

        return $months;
    }
}
