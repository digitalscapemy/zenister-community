<?php

namespace App\Console\Commands;

use App\Enums\BatchStatus;
use App\Models\DataExport;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Deletes data that is older than config/retention.php allows (PDPA:
 * personal data is not kept longer than its purpose needs). One section per
 * kind of data; a section whose number of days is empty keeps everything.
 *
 * Rows are deleted a thousand at a time, so no statement holds a table for
 * long and a run that is stopped is simply carried on by the next one.
 *
 * Not here, because they have their own command: flow runs (`flows:run`),
 * webhook deliveries (`webhooks:work`), insights (`insights:prune`), media
 * (`media:prune`), OAuth tokens (`passport:purge`).
 */
#[Signature('retention:prune {--only=* : Run only these sections (inbox, audit, publish-attempts, batches, notifications, upload-links, exports)}')]
#[Description('Delete data older than the retention periods in config/retention.php')]
class PruneRetention extends Command
{
    private const CHUNK = 1000;

    public function handle(): int
    {
        $sections = [
            'inbox' => fn () => $this->inbox(),
            'audit' => fn () => $this->audit(),
            'publish-attempts' => fn () => $this->publishAttempts(),
            'batches' => fn () => $this->batches(),
            'notifications' => fn () => $this->notifications(),
            'upload-links' => fn () => $this->uploadLinks(),
            'exports' => fn () => $this->exports(),
        ];

        /** @var list<string> $only */
        $only = (array) $this->option('only');

        if (array_diff($only, array_keys($sections)) !== []) {
            $this->components->error('Unknown section. Choose from: '.implode(', ', array_keys($sections)).'.');

            return self::INVALID;
        }

        $failed = false;

        foreach ($sections as $name => $run) {
            if ($only !== [] && ! in_array($name, $only, true)) {
                continue;
            }

            try {
                $this->components->twoColumnDetail($name, (string) $run());
            } catch (Throwable $e) {
                // One section failing must not keep the others from running.
                report($e);
                $failed = true;
                $this->components->twoColumnDetail($name, 'failed');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Conversations nobody wrote in for the retention period, with their
     * messages and notes. These hold what people outside the workspace wrote.
     */
    private function inbox(): string
    {
        $before = $this->cutoff('retention.inbox_days');

        if ($before === null) {
            return 'kept';
        }

        $threads = 0;

        do {
            $ids = DB::table('inbox_threads')->where('last_message_at', '<', $before)->limit(200)->pluck('id')->all();

            if ($ids !== []) {
                $this->deleteInChunks('inbox_messages', fn () => DB::table('inbox_messages')->whereIn('thread_id', $ids));
                DB::table('inbox_notes')->whereIn('thread_id', $ids)->delete();
                $threads += DB::table('inbox_threads')->whereIn('id', $ids)->delete();
            }
        } while ($ids !== []);

        return "{$threads} conversations deleted";
    }

    private function audit(): string
    {
        $before = $this->cutoff('retention.audit_days');

        if ($before === null) {
            return 'kept';
        }

        // Through the query builder: the AuditLog model refuses deletes on purpose.
        return $this->deleteInChunks('audit_logs', fn () => DB::table('audit_logs')->where('created_at', '<', $before)).' entries deleted';
    }

    private function publishAttempts(): string
    {
        $before = $this->cutoff('retention.publish_attempts_days');

        if ($before === null) {
            return 'kept';
        }

        return $this->deleteInChunks('publish_attempts', fn () => DB::table('publish_attempts')->where('started_at', '<', $before)).' attempts deleted';
    }

    /**
     * Batches whose every row became a post: the posts stay, the grid goes.
     */
    private function batches(): string
    {
        $before = $this->cutoff('retention.batches_days');

        if ($before === null) {
            return 'kept';
        }

        $batches = 0;

        do {
            $ids = DB::table('batch_imports')
                ->where('status', BatchStatus::Completed->value)
                ->where('completed_at', '<', $before)
                ->limit(50)
                ->pluck('id')
                ->all();

            if ($ids !== []) {
                $this->deleteInChunks('batch_rows', fn () => DB::table('batch_rows')->whereIn('batch_import_id', $ids));
                $batches += DB::table('batch_imports')->whereIn('id', $ids)->delete();
            }
        } while ($ids !== []);

        return "{$batches} batches deleted";
    }

    private function notifications(): string
    {
        $readBefore = $this->cutoff('retention.notifications_read_days');
        $anyBefore = $this->cutoff('retention.notifications_days');

        if ($readBefore === null && $anyBefore === null) {
            return 'kept';
        }

        $deleted = 0;

        if ($readBefore !== null) {
            $deleted += $this->deleteInChunks('notifications', fn () => DB::table('notifications')->whereNotNull('read_at')->where('read_at', '<', $readBefore));
        }

        if ($anyBefore !== null) {
            $deleted += $this->deleteInChunks('notifications', fn () => DB::table('notifications')->where('created_at', '<', $anyBefore));
        }

        return "{$deleted} notifications deleted";
    }

    /**
     * Upload links that expired or were used up. The files uploaded through them stay in the library.
     */
    private function uploadLinks(): string
    {
        $before = $this->cutoff('retention.upload_links_days');

        if ($before === null) {
            return 'kept';
        }

        return $this->deleteInChunks('media_upload_links', fn () => DB::table('media_upload_links')->where(fn (Builder $query) => $query
            ->where('completed_at', '<', $before)
            ->orWhere(fn (Builder $open) => $open->whereNull('completed_at')->where('expires_at', '<', $before)))).' links deleted';
    }

    /**
     * Data exports: the archive leaves the disk when its download period
     * ends, and the request itself some time later.
     */
    private function exports(): string
    {
        $files = 0;

        DataExport::query()
            ->whereNotNull('path')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '<=', now()))
            ->chunkById(100, function ($exports) use (&$files) {
                foreach ($exports as $export) {
                    Storage::disk($export->disk)->delete((string) $export->path);
                    $export->forceFill(['path' => null, 'size_bytes' => null, 'status' => DataExport::EXPIRED])->save();
                    $files++;
                }
            });

        // A request whose job never finished.
        DataExport::query()
            ->where('status', DataExport::PENDING)
            ->where('created_at', '<', now()->subDay())
            ->update(['status' => DataExport::FAILED, 'error' => 'timed_out']);

        $rows = 0;
        $recordDays = config('retention.exports.record_days');

        if (is_int($recordDays) && $recordDays > 0) {
            $before = now()->subDays((int) config('retention.exports.download_days', 7) + $recordDays);
            $rows = $this->deleteInChunks('data_exports', fn () => DB::table('data_exports')->whereNull('path')->where('created_at', '<', $before));
        }

        return "{$files} archives removed, {$rows} requests deleted";
    }

    /**
     * The moment before which rows of a section are deleted; null = keep everything.
     */
    private function cutoff(string $key): ?CarbonInterface
    {
        $days = config($key);

        return is_int($days) && $days > 0 ? now()->subDays($days) : null;
    }

    /**
     * Delete everything a query matches, a chunk at a time.
     *
     * @param  Closure(): Builder  $query  A fresh query on `$table` on each call.
     */
    private function deleteInChunks(string $table, Closure $query, string $key = 'id'): int
    {
        $deleted = 0;

        do {
            $ids = $query()->limit(self::CHUNK)->pluck($key)->all();

            if ($ids !== []) {
                $deleted += DB::table($table)->whereIn($key, $ids)->delete();
            }
        } while (count($ids) === self::CHUNK);

        return $deleted;
    }
}
