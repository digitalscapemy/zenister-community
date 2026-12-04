<?php

namespace App\Actions\Account;

use App\Audit\Audit;
use App\Jobs\BuildDataExport;
use App\Models\DataExport;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Ask for a copy of your data. One request per
 * `retention.exports.request_every_hours` hours; a request that failed does
 * not count. The archive is built by a queued job.
 */
class RequestDataExport
{
    /**
     * When the person may ask again, or null when they may ask now.
     */
    public function nextAllowedAt(User $user): ?CarbonInterface
    {
        $hours = max(1, (int) config('retention.exports.request_every_hours', 24));

        $last = DataExport::query()
            ->where('user_id', $user->id)
            ->where('status', '!=', DataExport::FAILED)
            ->latest('created_at')
            ->first();

        if ($last === null || $last->created_at === null) {
            return null;
        }

        $next = $last->created_at->copy()->addHours($hours);

        return $next->isFuture() ? $next : null;
    }

    /**
     * @return DataExport|null Null when it is too soon.
     */
    public function handle(User $user): ?DataExport
    {
        $export = DB::transaction(function () use ($user) {
            // One request at a time per person: two clicks make one export.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            if ($this->nextAllowedAt($user) !== null) {
                return null;
            }

            $export = DataExport::query()->create([
                'user_id' => $user->id,
                'status' => DataExport::PENDING,
                'disk' => (string) config('retention.exports.disk', 'local'),
            ]);

            Audit::record('account.data_export.requested', $export, actor: $user);

            return $export;
        });

        if ($export !== null) {
            BuildDataExport::dispatch($export->id);
        }

        return $export;
    }
}
