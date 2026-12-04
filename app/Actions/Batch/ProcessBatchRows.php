<?php

namespace App\Actions\Batch;

use App\Actions\Media\ImportMediaFromUrl;
use App\Actions\Posts\SavePost;
use App\Actions\Posts\SchedulePost;
use App\Batch\RowChecker;
use App\Batch\RowContext;
use App\Enums\BatchRowStatus;
use App\Enums\BatchStatus;
use App\Exceptions\EntitlementException;
use App\Exceptions\MediaProblem;
use App\Exceptions\PlanLimitReached;
use App\Exceptions\Posts\PostException;
use App\Exceptions\Posts\PostValidationFailed;
use App\Models\BatchImport;
use App\Models\BatchRow;
use App\Models\User;
use App\Notifications\Posts\BatchFinishedNotification;
use App\Webhooks\WebhookEvents;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * One chunk of a scheduling run: turn queued rows into scheduled posts.
 *
 * Each row is its own short transaction: the draft is written (SavePost),
 * scheduled (SchedulePost, with its preflight and its quota reservation)
 * and the row is pointed at the post, all or nothing. So:
 *   - a row can never make two posts: it is locked and read again inside
 *     the transaction, and only a `queued` row without a post goes on;
 *   - a crash leaves every row either done or still queued, and the next
 *     chunk (or "Schedule" pressed again) carries on from there;
 *   - 1,000 rows never sit in one long transaction.
 *
 * A row that cannot be scheduled (does not fit a channel any more, the
 * time has passed, the allowance ran out, a media link is dead) is marked
 * `failed` with the reason and stays in the batch. The run goes on.
 */
class ProcessBatchRows
{
    /** Rows handled per chunk, when time does not run out first. */
    public const CHUNK = 100;

    /** Seconds one chunk may work before it hands over to the next. */
    public const SECONDS = 40;

    /** @var array<string, string> Links that could not be imported in this chunk => why. Not tried again for the next row. */
    private array $deadLinks = [];

    public function __construct(
        private RowChecker $checker,
        private SavePost $save,
        private SchedulePost $schedule,
        private ImportMediaFromUrl $import,
    ) {}

    /**
     * @return bool Whether queued rows are left for another chunk.
     */
    public function handle(string $batchId, int $limit = self::CHUNK, int $seconds = self::SECONDS): bool
    {
        // One worker per batch. A second job finds the lock taken and leaves the rows to the first.
        $lock = Cache::lock("batch-run:{$batchId}", 150);

        if (! $lock->get()) {
            return false;
        }

        try {
            return $this->run($batchId, $limit, $seconds);
        } finally {
            $lock->release();
        }
    }

    private function run(string $batchId, int $limit, int $seconds): bool
    {
        $batch = BatchImport::query()->with('team')->find($batchId);

        if ($batch === null || $batch->status !== BatchStatus::Scheduling) {
            return false;
        }

        $this->deadLinks = [];

        $actor = $batch->scheduled_by === null ? null : User::query()->find($batch->scheduled_by);
        $context = $this->checker->context($batch);
        $deadline = microtime(true) + $seconds;

        $rows = BatchRow::query()
            ->where('batch_import_id', $batch->id)
            ->where('status', BatchRowStatus::Queued->value)
            ->orderBy('row_no')
            ->limit($limit)
            ->get();

        foreach ($rows as $index => $row) {
            if ($index > 0 && microtime(true) > $deadline) {
                break;
            }

            if ($actor === null) {
                $this->fail($row, 'not_allowed', 'channels', 'The member who scheduled this batch is no longer in the workspace. Schedule it again.');
            } else {
                $this->row($batch, $context, $actor, $row);
            }

            if ($index % 10 === 9) {
                BatchImport::query()->whereKey($batch->id)->update(['progress_at' => now()]);
            }
        }

        $more = BatchRow::query()->where('batch_import_id', $batch->id)->where('status', BatchRowStatus::Queued->value)->exists();

        $counts = $batch->syncCounts();

        if ($more) {
            $batch->forceFill(['progress_at' => now()])->save();

            return true;
        }

        $open = $counts[BatchRowStatus::Valid->value] + $counts[BatchRowStatus::Invalid->value] + $counts[BatchRowStatus::Failed->value];

        $batch->forceFill([
            // Rows that stayed behind keep the batch open, to be fixed and scheduled again.
            'status' => $open === 0 ? BatchStatus::Completed : BatchStatus::Ready,
            'progress_at' => now(),
            'completed_at' => now(),
        ])->save();

        // Outbound webhook `batch.completed`: this round of scheduling is over.
        rescue(fn () => app(WebhookEvents::class)->batchCompleted($batch));

        rescue(fn () => BatchFinishedNotification::announce($batch));

        return false;
    }

    private function row(BatchImport $batch, RowContext $context, User $actor, BatchRow $row): void
    {
        try {
            $result = $this->checker->check($context, $row->data);

            if ($result->pendingLinks !== []) {
                $this->importLinks($batch, $context, $actor, $result->pendingLinks);

                $result = $this->checker->check($context, $row->data);
            }

            if (! $result->valid() || $result->at === null) {
                $row->forceFill(['status' => BatchRowStatus::Failed, 'issues' => $result->issues])->save();

                return;
            }

            DB::transaction(function () use ($batch, $context, $actor, $row, $result) {
                $locked = BatchRow::query()->whereKey($row->id)->lockForUpdate()->first();

                // Already done by another run, or removed: nothing to do, and nothing is created.
                if ($locked === null || $locked->status !== BatchRowStatus::Queued || $locked->post_id !== null) {
                    return;
                }

                $post = $this->save->handle($actor, $batch->team, $result->input);
                $post->forceFill(['origin' => 'batch', 'batch_import_id' => $batch->id])->save();

                $this->schedule->handle($actor, $post, $result->at, $context->timezone);

                $locked->forceFill([
                    'status' => BatchRowStatus::Scheduled,
                    'post_id' => $post->id,
                    'issues' => $result->issues === [] ? null : $result->issues,
                ])->save();
            });
        } catch (PostValidationFailed $e) {
            $issues = [];

            foreach ($e->report->errors() as $issue) {
                $issues[] = ['severity' => 'error', 'code' => $issue['code'], 'field' => 'channels', 'message' => $issue['message'], 'channel_id' => $issue['channel_id']];
            }

            $row->forceFill(['status' => BatchRowStatus::Failed, 'issues' => $issues])->save();
        } catch (ValidationException $e) {
            $this->fail($row, 'validation_failed', 'date', (string) (collect($e->errors())->flatten()->first() ?? 'This row could not be scheduled.'));
        } catch (PlanLimitReached) {
            $this->fail($row, 'plan_limit_reached', 'date', 'Your plan\'s posts for that month ran out before this row. Move it to another month, or upgrade.');
        } catch (MediaProblem $e) {
            $this->fail($row, 'media_import_failed', 'media', $e->getMessage());
        } catch (AuthorizationException|EntitlementException|PostException $e) {
            $this->fail($row, 'not_allowed', 'channels', $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            $this->fail($row, 'internal_error', 'text', 'Something went wrong on our side while scheduling this row. Schedule the batch again to retry it.');
        }
    }

    /**
     * Bring a row's media links into the library. A link is fetched once
     * per batch: what it became is remembered on the batch, so rows that
     * share a picture, and runs that are repeated, do not download it again.
     *
     * @param  list<string>  $links
     *
     * @throws MediaProblem|AuthorizationException
     */
    private function importLinks(BatchImport $batch, RowContext $context, User $actor, array $links): void
    {
        foreach ($links as $link) {
            if (isset($context->mediaMap[$link])) {
                continue;
            }

            try {
                if (isset($this->deadLinks[$link])) {
                    throw new MediaProblem('import_failed', $this->deadLinks[$link]);
                }

                $media = $this->import->handle($batch->team, $actor, $link);
            } catch (MediaProblem $e) {
                $this->deadLinks[$link] = $e->getMessage();

                throw new MediaProblem($e->problem, 'We could not import '.Str::limit($link, 80).'. '.$e->getMessage());
            } catch (PlanLimitReached) {
                throw new MediaProblem('storage_full', 'We could not import '.Str::limit($link, 80).'. Your workspace is out of media storage.');
            }

            $context->mediaMap[$link] = $media->id;

            $batch->forceFill(['media_map' => $context->mediaMap])->save();
        }
    }

    private function fail(BatchRow $row, string $code, string $field, string $message): void
    {
        $row->forceFill([
            'status' => BatchRowStatus::Failed,
            'issues' => [['severity' => 'error', 'code' => $code, 'field' => $field, 'message' => $message, 'channel_id' => null]],
        ])->save();
    }
}
