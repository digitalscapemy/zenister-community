<?php

namespace App\Flows;

use App\Actions\Engine\StartAfterPublish;
use App\Audit\Audit;
use App\Audit\AuditVia;
use App\Enums\TeamRole;
use App\Flows\Contracts\InboxGateway;
use App\Flows\Steps\AddFirstCommentStep;
use App\Flows\Steps\CreatePostStep;
use App\Flows\Steps\DeleteAfterStep;
use App\Flows\Steps\InboxReplyStep;
use App\Flows\Steps\NotifyStep;
use App\Flows\Steps\RepostAfterStep;
use App\Flows\Steps\SendWebhookStep;
use App\Flows\Steps\Step;
use App\Flows\Steps\StepFailed;
use App\Flows\Steps\StepInput;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\PostTarget;
use App\Models\User;
use App\Notifications\Flows\FlowPausedNotification;
use App\Notifications\Posts\AfterPublishFailedNotification;
use App\Posts\AfterPublishOutcomes;
use App\Webhooks\WebhookEvents;
use App\Webhooks\WebhookEventType;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Carries one run of a flow forward: its actions, in order, until one has
 * to wait, one fails, or all are done. See docs/ARCHITECTURE.md section 7.3.
 *
 * - Everything a run still has to do is in its row (`flow_runs`): the
 *   actions as they were when it started, how each went, and `resume_at`
 *   for the one that waits. A restart loses nothing; the queue only
 *   carries a hint and `flows:run` picks up whatever is due.
 * - A run is claimed with a lease before anything happens, so a job that
 *   arrives twice, or at the same moment as the scheduler, does the work
 *   once. An action that succeeded is never run again.
 * - An action that was cut off half way (the worker died) is run again
 *   only when that does no harm; one that speaks on a platform is failed
 *   instead, so nothing is ever said twice.
 * - An action that fails stops the run. A flow whose runs keep failing
 *   pauses itself and tells its owner.
 * - A run that was written while every place of the hour was taken has no
 *   place yet (`admitted_at` is null): it takes one here when one is free,
 *   and is put down again until then (HourlyLimit).
 * - A test that sends nothing (`is_test` and `dry_run`) never calls an
 *   action: each one only says what it would do (DryRun). No test is
 *   counted on its flow, moves its fuse or is sent as a webhook event.
 */
class FlowRunner
{
    /** Tries an action gets when its failure is worth trying again. */
    public const MAX_ATTEMPTS = 3;

    public function __construct(private Container $container) {}

    /**
     * @return FlowRun|null The run after this pass, or null when there was nothing to do (not due, taken by another worker, gone).
     */
    public function run(string $runId): ?FlowRun
    {
        if (! $this->claim($runId)) {
            return null;
        }

        $run = FlowRun::query()->with('flow.team')->find($runId);

        if ($run === null) {
            return null;
        }

        $flow = $run->flow;

        // The carrier of the composer's "after publish" runs is soft-deleted on purpose, so no screen lists it.
        if ($flow->trashed() && $flow->recipe_key !== StartAfterPublish::RECIPE) {
            return $this->finish($run, RunStatus::Skipped, 'The flow was deleted before this run finished.');
        }

        if ($run->admitted_at === null && ! $this->admit($run)) {
            return $run;
        }

        $run->started_at ??= CarbonImmutable::now();
        $context = TriggerContext::fromArray($run->context);
        $actor = self::actor($flow);
        $actions = $run->actions;
        $dry = $run->is_test && $run->dry_run;

        for ($index = $run->current_step; $index < count($actions); $index++) {
            $type = ActionType::tryFrom((string) ($actions[$index]['type'] ?? ''));
            $config = (array) ($actions[$index]['config'] ?? []);
            $state = $this->state($run, $index);

            if ($state['status'] === 'succeeded') {
                continue;
            }

            if ($type === null) {
                return $this->failStep($run, $index, new StepFailed('unknown_action', 'This version of Zenister does not know this action.'));
            }

            // Replies and direct messages go through the Inbox: the workspace's plan must still include it.
            if ($type->needsInbox() && ($refusal = $this->container->make(InboxAccess::class)->refusal($flow->team)) !== null) {
                return $this->failStep($run, $index, new StepFailed(str_contains($refusal, 'plan') ? 'inbox_not_in_plan' : 'needs_inbox', $refusal), $state);
            }

            // Still marked as running: an earlier worker never came back from it.
            if ($state['status'] === 'running' && ! $type->isRepeatable()) {
                return $this->failStep($run, $index, new StepFailed('unknown_outcome', 'This action was interrupted and Zenister cannot tell whether it went through, so it was not tried again.'));
            }

            if ($dry) {
                try {
                    $output = $this->container->make(DryRun::class)->describe($type, $config, (int) ($actions[$index]['delay_minutes'] ?? 0), $context, $flow, $actor);
                } catch (StepFailed $failure) {
                    return $this->failStep($run, $index, $failure, $state);
                }

                $run->current_step = $index + 1;
                $this->save($run, $index, [...$state, 'status' => 'succeeded', 'output' => $output, 'error' => null, 'started_at' => now()->toIso8601String(), 'finished_at' => now()->toIso8601String()]);

                continue;
            }

            $step = $this->step($type);

            if ($state['status'] === 'pending') {
                $state['wait_until'] = self::waitUntil($step->notBefore($config, $context), (int) ($actions[$index]['delay_minutes'] ?? 0))?->toIso8601String();
            }

            if ($state['wait_until'] !== null && CarbonImmutable::parse($state['wait_until'])->isFuture()) {
                return $this->wait($run, $index, [...$state, 'status' => 'waiting']);
            }

            $state = [...$state, 'status' => 'running', 'attempts' => $state['attempts'] + 1, 'started_at' => $state['started_at'] ?? now()->toIso8601String()];
            $this->save($run, $index, $state);

            try {
                $input = new StepInput(
                    $flow,
                    $run,
                    $flow->team,
                    $index,
                    $config,
                    $context,
                    $actor,
                    $state['output'],
                    function (array $progress) use ($run, $index, &$state) {
                        $state['output'] = [...$state['output'], ...$progress];
                        $this->save($run, $index, $state);
                    },
                );

                // What the step does is audited as the flow's doing (App\Audit\AuditVia). The carrier of the
                // composer's "after publish" actions is not a flow anybody built: those stay the post's own.
                $output = $flow->recipe_key === StartAfterPublish::RECIPE
                    ? $step->run($input)
                    : AuditVia::flow($flow, $actor, fn () => $step->run($input));
            } catch (StepFailed $failure) {
                if ($failure->retryable && $state['attempts'] < self::MAX_ATTEMPTS) {
                    return $this->wait($run, $index, [
                        ...$state,
                        'status' => 'waiting',
                        'wait_until' => now()->addMinutes(2 ** $state['attempts'])->toIso8601String(),
                        'error' => ['code' => $failure->reason, 'message' => $failure->getMessage()],
                    ]);
                }

                return $this->failStep($run, $index, $failure, $state);
            } catch (Throwable $e) {
                report($e);

                return $this->failStep($run, $index, new StepFailed('unexpected', 'Something went wrong on our side while running this action.'), $state);
            }

            $run->current_step = $index + 1;
            // What the action remembered along the way is part of what it did.
            $this->save($run, $index, [...$state, 'status' => 'succeeded', 'output' => [...$state['output'], ...$output], 'error' => null, 'finished_at' => now()->toIso8601String()]);
        }

        return $this->finish($run, RunStatus::Succeeded, null);
    }

    /**
     * Close a run and count it on its flow. A failure moves the fuse; a
     * success resets it; a skipped run leaves it alone.
     */
    public function finish(FlowRun $run, RunStatus $status, ?string $error): FlowRun
    {
        $run->forceFill([
            'status' => $status,
            'error' => $error === null ? null : Str::limit($error, 1000, ''),
            'resume_at' => null,
            'lease_expires_at' => null,
            'finished_at' => now(),
        ])->save();

        // A test says nothing about how the flow is doing.
        if ($run->is_test) {
            return $run;
        }

        $flow = Flow::withTrashed()->whereKey($run->flow_id);

        // A run that was retried was counted the first time it finished.
        if ($run->retries > 0) {
            $flow->clone()->update(['last_run_at' => now(), 'last_run_status' => $status->value]);
        } else {
            $flow->clone()->increment('run_count', 1, ['last_run_at' => now(), 'last_run_status' => $status->value]);
        }

        if ($status === RunStatus::Succeeded) {
            $flow->clone()->where('consecutive_failures', '>', 0)->update(['consecutive_failures' => 0]);
        }

        if ($status === RunStatus::Failed) {
            $flow->clone()->increment('consecutive_failures');
            $this->checkFuse($run->flow_id, (string) $error);
            $this->tellAuthor($run);
        }

        $this->announce($run, $status);

        return $run;
    }

    /**
     * Tell the webhook endpoints of the workspace how the run ended
     * (docs/API.md section 5.2: `flow_run.succeeded`, `flow_run.failed`).
     * Skipped runs are not announced.
     */
    private function announce(FlowRun $run, RunStatus $status): void
    {
        $type = match ($status) {
            RunStatus::Succeeded => WebhookEventType::FlowRunSucceeded,
            RunStatus::Failed => WebhookEventType::FlowRunFailed,
            default => null,
        };

        if ($type === null) {
            return;
        }

        $channel = $run->context['facts']['channel_id'] ?? null;

        try {
            $this->container->make(WebhookEvents::class)->emit(
                $run->team_id,
                $type,
                fn () => ['flow_run' => FlowPresenter::webhook($run)],
                // The channel the trigger was about, for endpoints that filter by channel.
                is_string($channel) ? [$channel] : [],
            );
        } catch (Throwable $e) {
            // What a flow did never depends on a webhook going out.
            report($e);
        }
    }

    /**
     * A first comment, repost or delete later of the composer failed: tell
     * the post's author, as a failed publish does. Each time it fails, so
     * also after a "Try again" that failed again.
     */
    private function tellAuthor(FlowRun $run): void
    {
        $targetId = AfterPublishOutcomes::targetId($run);

        if ($targetId === null) {
            return;
        }

        try {
            $target = PostTarget::query()->where('team_id', $run->team_id)->with(['post.author', 'post.team', 'channel'])->find($targetId);
            $author = $target?->post->author;

            if ($target !== null && $author !== null) {
                $author->notify(new AfterPublishFailedNotification($target->post, $target, $run));
            }
        } catch (Throwable $e) {
            // How a run ended never depends on a notification going out.
            report($e);
        }
    }

    /**
     * Give a run that waits for a place under the hourly limit its place,
     * when one is free. One run of a flow at a time, so two that are
     * picked up together cannot both take the last place.
     *
     * @return bool False when the hour is still full: the run was put down again until a place frees up.
     */
    private function admit(FlowRun $run): bool
    {
        return DB::transaction(function () use ($run) {
            Flow::withTrashed()->whereKey($run->flow_id)->lockForUpdate()->first();

            if ($run->is_test || ! HourlyLimit::isFull($run->flow_id)) {
                $run->forceFill(['admitted_at' => CarbonImmutable::now()])->save();

                return true;
            }

            $run->forceFill([
                'status' => RunStatus::Pending,
                'resume_at' => HourlyLimit::freeAt($run->flow_id),
                'lease_expires_at' => null,
            ])->save();

            return false;
        });
    }

    /**
     * The member a flow acts as: see FlowActor.
     */
    public static function actor(Flow $flow): ?User
    {
        return FlowActor::for($flow);
    }

    /**
     * Take the run for this pass. Only one caller gets it, and only when it is due.
     */
    private function claim(string $runId): bool
    {
        return FlowRun::query()
            ->whereKey($runId)
            ->where(fn ($query) => $query
                ->where(fn ($due) => $due
                    ->whereIn('status', [RunStatus::Pending->value, RunStatus::Waiting->value])
                    ->where('resume_at', '<=', now()))
                // A worker that died leaves a running run behind; its lease runs out.
                ->orWhere(fn ($lost) => $lost
                    ->where('status', RunStatus::Running->value)
                    ->where('lease_expires_at', '<', now())))
            ->update([
                'status' => RunStatus::Running->value,
                'lease_expires_at' => now()->addSeconds((int) config('flows.lease_seconds')),
                'updated_at' => now(),
            ]) === 1;
    }

    /**
     * The later of what the action needs and its own "wait first".
     */
    private static function waitUntil(?CarbonImmutable $notBefore, int $delayMinutes): ?CarbonImmutable
    {
        $delayed = $delayMinutes > 0 ? CarbonImmutable::now()->addMinutes($delayMinutes) : null;

        if ($notBefore === null || $delayed === null) {
            return $notBefore ?? $delayed;
        }

        return $notBefore->max($delayed);
    }

    /**
     * How one action of the run stands.
     *
     * @return array{type: string|null, status: string, attempts: int, output: array<string, mixed>, error: array{code: string, message: string}|null, wait_until: string|null, started_at: string|null, finished_at: string|null}
     */
    private function state(FlowRun $run, int $index): array
    {
        $state = $run->steps[$index] ?? [];

        return [
            'type' => $run->actions[$index]['type'] ?? null,
            'status' => (string) ($state['status'] ?? 'pending'),
            'attempts' => (int) ($state['attempts'] ?? 0),
            'output' => (array) ($state['output'] ?? []),
            'error' => $state['error'] ?? null,
            'wait_until' => $state['wait_until'] ?? null,
            'started_at' => $state['started_at'] ?? null,
            'finished_at' => $state['finished_at'] ?? null,
        ];
    }

    /**
     * Write one action's state down, and keep the lease alive.
     *
     * @param  array<string, mixed>  $state
     */
    private function save(FlowRun $run, int $index, array $state): void
    {
        $steps = $run->steps ?? [];
        $steps[$index] = $state;

        $run->steps = $steps;
        $run->lease_expires_at = CarbonImmutable::now()->addSeconds((int) config('flows.lease_seconds'));
        $run->save();
    }

    /**
     * Put the run down until the action's time comes.
     *
     * @param  array<string, mixed>  $state
     */
    private function wait(FlowRun $run, int $index, array $state): FlowRun
    {
        $run->status = RunStatus::Waiting;
        $run->current_step = $index;
        $run->resume_at = CarbonImmutable::parse((string) $state['wait_until']);
        $this->save($run, $index, $state);

        $run->forceFill(['lease_expires_at' => null])->save();

        return $run;
    }

    /**
     * @param  array<string, mixed>|null  $state
     */
    private function failStep(FlowRun $run, int $index, StepFailed $failure, ?array $state = null): FlowRun
    {
        $state ??= $this->state($run, $index);

        $run->current_step = $index;
        $this->save($run, $index, [
            ...$state,
            'status' => 'failed',
            'output' => [...(array) ($state['output'] ?? []), ...$failure->output],
            'error' => ['code' => $failure->reason, 'message' => $failure->getMessage()],
            'finished_at' => now()->toIso8601String(),
        ]);

        return $this->finish($run, RunStatus::Failed, $failure->getMessage());
    }

    /**
     * The fuse: a flow whose runs failed too many times in a row pauses
     * itself, says so in the audit log and tells its owner. Once.
     */
    private function checkFuse(string $flowId, string $lastError): void
    {
        $limit = (int) config('flows.pause_after_failures');

        $paused = Flow::query()
            ->whereKey($flowId)
            ->where('status', FlowStatus::Active->value)
            ->where('consecutive_failures', '>=', $limit)
            ->update([
                'status' => FlowStatus::Errored->value,
                'paused_reason' => Str::limit("Paused after {$limit} runs failed in a row. The last one: {$lastError}", 500, ''),
                'updated_at' => now(),
            ]);

        if ($paused !== 1) {
            return;
        }

        $flow = Flow::query()->with('team')->find($flowId);

        if ($flow === null) {
            return;
        }

        Audit::system('flow.paused_by_system', $flow, ['consecutive_failures' => $flow->consecutive_failures], $flow->team, $flow->name);

        try {
            $people = User::query()
                ->where(fn ($query) => $query
                    ->whereKey($flow->created_by)
                    ->orWhereHas('teamMemberships', fn ($members) => $members
                        ->where('team_id', $flow->team_id)
                        ->where('role', TeamRole::Owner->value)))
                ->whereHas('teamMemberships', fn ($members) => $members->where('team_id', $flow->team_id))
                ->get();

            Notification::send($people, new FlowPausedNotification($flow));
        } catch (Throwable $e) {
            // A notification that cannot be sent must not undo the pause.
            report($e);
        }
    }

    private function step(ActionType $type): Step
    {
        return match ($type) {
            ActionType::CreatePost => $this->container->make(CreatePostStep::class),
            ActionType::AddFirstComment => $this->container->make(AddFirstCommentStep::class),
            ActionType::RepostAfter => $this->container->make(RepostAfterStep::class),
            ActionType::DeleteAfter => $this->container->make(DeleteAfterStep::class),
            ActionType::SendWebhook => $this->container->make(SendWebhookStep::class),
            ActionType::Notify => $this->container->make(NotifyStep::class),
            ActionType::ReplyComment, ActionType::SendDm => new InboxReplyStep($this->container->make(InboxGateway::class), $type),
        };
    }
}
