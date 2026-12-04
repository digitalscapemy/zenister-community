<?php

namespace App\Actions\Engine;

use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RestartPlan;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\ErrorKind;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepPlan;
use App\Connectors\Runtime\StepResult;
use App\Entitlements\PlanEnforcement;
use App\Enums\ChannelStatus;
use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Enums\PublishErrorClass;
use App\Events\Posts\PostTargetFailed;
use App\Events\Posts\PostTargetPublished;
use App\Jobs\DispatchChannelTargetsJob;
use App\Models\Channel;
use App\Models\PostTarget;
use App\Models\PublishAttempt;
use App\Models\PublishStep;
use App\Notifications\Posts\PostFailedNotification;
use App\Posts\LostLease;
use App\Posts\PublishingPolicy;
use App\Posts\TargetContentResolver;
use App\Posts\UnknownOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Publishes ONE claimed target, step by step, with checkpoints. See
 * docs/ARCHITECTURE.md sections 5.3 and 5.5.
 *
 * What makes a double post impossible:
 *   1. Every write names the lease token: a job whose lease was taken over
 *      changes nothing.
 *   2. A step is written `started` (committed) BEFORE the platform is called
 *      and `succeeded` with its result after.
 *   3. When resuming, succeeded steps are skipped and their results reused.
 *   4. A non-repeatable step found `started` without an answer is never run
 *      again blindly: the connector is asked (`reconcile()`) whether it
 *      happened. If nobody can tell, the target fails and waits for a person.
 *   5. A connector may ask to run the plan again from an earlier step (an
 *      upload session died: RestartPlan). Only steps that cannot have
 *      created the public post lose their checkpoint, and only a few times.
 *
 * One channel, one post at a time (docs/ARCHITECTURE.md section 5.6):
 *   - a run holds the channel's publish lock (ChannelPublishLock) from its
 *     first look at the channel to its last write, and lets go in `finally`;
 *     a target that finds the channel busy goes back to waiting
 *     (HoldReason::ChannelBusy) without using an attempt, and the run that
 *     finishes wakes the next one;
 *   - a target that is about to START waits out the gap after the channel's
 *     last post and the caps per hour and per day (ChannelPacing), and is
 *     held when it is beyond the plan's monthly allowance (PlanEnforcement).
 *   Posts made with a test API key never reach a platform: no lock, no pacing.
 *
 * The connector never decides about retries. This class does, by ErrorKind:
 *   transient        retry with backoff (1m, 5m, 15m, 1h), 5 attempts, then failed
 *   rate_limited     wait what the platform asks, outside the attempt budget, at most 24h
 *   auth             refresh once and try again; else the channel needs a
 *                    reconnect and the target is HELD (not failed)
 *   app_credentials  held; looked at again later; the channel is not touched
 *   permanent / invalid_input / unsupported   failed, with the reason in plain words
 */
class PublishTarget
{
    private ?PublishStep $activeStep = null;

    private ?Step $activeStepDefinition = null;

    private ?StepPlan $activePlan = null;

    /** The token of the channel lock this run holds, to keep it alive with the lease. */
    private ?string $channelLock = null;

    public function __construct(
        private ConnectorRegistry $registry,
        private RefreshChannelToken $tokens,
        private TargetContentResolver $content,
        private TargetHolds $holds,
        private ReturnTargetsToDraft $toDraft,
        private SettlePost $settle,
        private StartAfterPublish $afterPublish,
        private ChannelPublishLock $locks,
        private ChannelPacing $pacing,
        private PlanEnforcement $plan,
    ) {}

    public function handle(string $targetId, string $leaseToken): void
    {
        $this->activeStep = $this->activeStepDefinition = $this->activePlan = $this->channelLock = null;

        $target = PostTarget::query()->with(['post.team', 'post.author', 'channel'])->find($targetId);

        // A job that is late, or whose target was claimed again, does nothing.
        if ($target === null || $target->lease_token !== $leaseToken || $target->status !== PostTargetStatus::Queued) {
            return;
        }

        $channel = $target->channel;

        if ($target->post->trashed() || $channel->disconnected_at !== null || $channel->status === ChannelStatus::Disconnected) {
            $this->abandon($target, $leaseToken);

            return;
        }

        // A simulated publish (test API key) talks to no platform: the channel is not taken.
        if (! $target->post->livemode) {
            $this->start($target, $channel, $leaseToken);

            return;
        }

        $lock = $this->locks->acquire($channel->id);

        if ($lock === null) {
            // Another post is going out on this channel. Wait for it, without using an attempt:
            // the run that finishes wakes this target, and `retry_seconds` is the safety net.
            $this->holds->hold($target, HoldReason::ChannelBusy, CarbonImmutable::now()->addSeconds(PublishingPolicy::channelLockRetry()), leaseToken: $leaseToken);
            $this->settle->handle($target->post_id);

            return;
        }

        $this->channelLock = $lock;

        try {
            $this->start($target, $channel, $leaseToken);
        } finally {
            $this->locks->release($channel->id, $lock);
            $this->channelLock = null;

            rescue(fn () => $this->wakeNext($channel));
        }
    }

    /**
     * Hold the target if it cannot go now; else take it and run its plan.
     */
    private function start(PostTarget $target, Channel $channel, string $leaseToken): void
    {
        if ($this->heldBeforeStart($target, $channel, $leaseToken)) {
            $this->settle->handle($target->post_id);

            return;
        }

        $taken = $this->guarded($target, $leaseToken, PostTargetStatus::Queued, [
            'status' => PostTargetStatus::Publishing->value,
            'lease_expires_at' => PublishingPolicy::leaseExpiry(),
            'hold_reason' => null,
            'held_at' => null,
        ]);

        if (! $taken) {
            return;
        }

        $attempt = $this->openAttempt($target);
        $this->settle->handle($target->post_id);

        try {
            $this->run($target, $channel, $leaseToken, $attempt);
        } catch (LostLease) {
            $this->closeAttempt($attempt, PublishAttempt::LOST_LEASE);
        } catch (UnknownOutcome $e) {
            $this->fail($target, $leaseToken, $attempt, PublishErrorClass::Retry, 'unknown_platform_error', $e->getMessage(), 'unknown_outcome', detail: ['unknown_outcome' => true]);
        } catch (RestartPlan $e) {
            $this->restart($target, $channel, $leaseToken, $attempt, $e);
        } catch (ConnectorException $e) {
            $this->closeStep($e);
            $this->classify($target, $channel, $leaseToken, $attempt, $e);
        } catch (Throwable $e) {
            report($e);
            $this->internal($target, $leaseToken, $attempt, $e);
        }
    }

    /**
     * Plan, then run every step that has not succeeded yet.
     *
     * @throws ConnectorException|LostLease|UnknownOutcome
     */
    private function run(PostTarget $target, Channel $channel, string $leaseToken, PublishAttempt $attempt): void
    {
        // Test mode (a `zen_test_` API key): the publish is simulated. Nothing
        // before this line talks to the platform, and nothing after it runs.
        if (! $target->post->livemode) {
            $this->published($target, $leaseToken, $attempt, 'test_'.$target->id, null);

            return;
        }

        $publisher = $this->registry->publisher($target->platform)
            ?? throw new LogicException("No publisher for [{$target->platform}].");

        $ctx = $this->tokens->freshContext($channel);

        $content = $this->content->for($target, $target->post);

        foreach ([...$content->media, ...array_merge(...array_column($content->chain, 'media'))] as $media) {
            if ($media['item'] === null || ! $media['item']->ready) {
                throw new PermanentError('A media file on this post is no longer available. Remove it or pick another, then try again.', 'media_rejected');
            }
        }

        $request = $content->toRequest();
        $plan = $publisher->plan($request);
        $this->activePlan = $plan;

        /** @var Collection<string, PublishStep> $rows */
        $rows = PublishStep::query()->where('post_target_id', $target->id)->get()->keyBy('step_key');

        $checkpoint = new Checkpoint;

        foreach ($rows as $row) {
            if ($row->status === PublishStep::SUCCEEDED) {
                $checkpoint = $checkpoint->with($row->step_key, (array) ($row->result['data'] ?? []));
            }
        }

        $refreshed = false;

        // When this run began (for the inline polls and the run budget), and when
        // the platform started processing, when it already had before this run.
        $runStarted = CarbonImmutable::now();
        $waitingSince = $target->processing_since === null ? null : CarbonImmutable::instance($target->processing_since);
        $stepsRun = 0;

        foreach ($plan->steps as $seq => $step) {
            $row = $rows->get($step->key);

            if ($row !== null && $row->status === PublishStep::SUCCEEDED) {
                // The publish itself was recorded but the target was not: finish the bookkeeping.
                if (is_array($row->result['published'] ?? null)) {
                    $this->published($target, $leaseToken, $attempt, (string) $row->result['published']['external_id'], $row->result['published']['url'] ?? null);

                    return;
                }

                continue;
            }

            // A long run (many upload slices) goes on in a fresh job before it nears the timeout.
            if ($stepsRun > 0 && self::secondsSince($runStarted) >= PublishingPolicy::runBudget()) {
                $this->wait($target, $leaseToken, $attempt, null, 1, $channel, $waitingSince);

                return;
            }

            $stepsRun++;
            $this->heartbeat($target, $leaseToken);

            $result = null;

            if ($row !== null && $row->status === PublishStep::STARTED && ! $step->repeatable) {
                $result = $this->reconcile($publisher, $step, $row, $request, $ctx, $checkpoint, $channel);
            }

            if ($result === null) {
                $row = $this->startStep($target, $step, $seq, $attempt, $row);
                $this->activeStep = $row;
                $this->activeStepDefinition = $step;

                try {
                    $result = $publisher->run($step, $request, $ctx, $checkpoint);
                } catch (ConnectorException $e) {
                    // A refused token: refresh once (under the channel's lock) and try this step once more.
                    if ($e->kind !== ErrorKind::Auth || $refreshed || $this->tokens->handle($channel, force: true) !== RefreshChannelToken::REFRESHED) {
                        throw $e;
                    }

                    $refreshed = true;
                    $ctx = $this->tokens->freshContext($channel);
                    $result = $publisher->run($step, $request, $ctx, $checkpoint);
                }
            } else {
                $this->activeStep = $row;
                $this->activeStepDefinition = $step;
            }

            // Not ready yet: a short wait is spent here and the step asked again (a
            // step that waits is repeatable, it only reads); a longer one goes back
            // to the queue without holding the worker.
            // How long THIS step has been waiting sets the pace (a thread's later parts
            // start fast again); the target's whole processing time sets the limit.
            $stepSince = null;

            while ($result->status === StepResult::WAIT) {
                $waitingSince ??= CarbonImmutable::now();
                $stepSince ??= isset($row->result['waiting_since']) ? CarbonImmutable::parse($row->result['waiting_since']) : CarbonImmutable::now();
                $delay = PublishingPolicy::pollDelay((int) $result->waitSeconds, self::secondsSince($stepSince));

                if (! PublishingPolicy::pollsInline($delay, self::secondsSince($runStarted))
                    || self::secondsSince($waitingSince) + $delay > PublishingPolicy::maxProcessingWait($target->platform)) {
                    $row->forceFill(['result' => ['waiting_since' => $stepSince->toIso8601String()]])->save();
                    $this->wait($target, $leaseToken, $attempt, $row, $delay, $channel, $waitingSince);

                    return;
                }

                Sleep::for($delay)->seconds();
                $this->heartbeat($target, $leaseToken);
                $result = $publisher->run($step, $request, $ctx, $checkpoint);
            }

            // The lease must still be ours before a result is written down.
            $this->heartbeat($target, $leaseToken);

            $row->forceFill([
                'status' => PublishStep::SUCCEEDED,
                'finished_at' => now(),
                'result' => [
                    'data' => $result->data,
                    ...($result->status === StepResult::PUBLISHED ? ['published' => ['external_id' => $result->externalId, 'url' => $result->url]] : []),
                ],
            ])->save();

            $this->activeStep = $this->activeStepDefinition = null;
            $checkpoint = $checkpoint->with($step->key, $result->data);

            if ($result->status === StepResult::PUBLISHED) {
                $this->published($target, $leaseToken, $attempt, (string) $result->externalId, $result->url);

                return;
            }
        }

        throw new LogicException("The plan for target [{$target->id}] ended without publishing.");
    }

    /**
     * A non-repeatable step was started and no answer was recorded: ask the
     * platform. Returns the step's result when it happened, null when it
     * certainly did not (safe to run).
     *
     * @throws UnknownOutcome when nobody can tell.
     */
    private function reconcile(Publisher $publisher, Step $step, PublishStep $row, PublishRequest $request, ChannelContext $ctx, Checkpoint $checkpoint, Channel $channel): ?StepResult
    {
        $asked = new Step($step->key, $step->repeatable, [...$step->payload, 'started_at' => $row->started_at->toIso8601String()]);

        $result = $publisher->reconcile($asked, $request, $ctx, $checkpoint);

        if ($result === null) {
            throw new UnknownOutcome("We're not sure this post went out. Check {$channel->name} before retrying.");
        }

        return $result->status === StepResult::ABSENT ? null : $result;
    }

    /**
     * Write `started` before the platform is called. The time of the very
     * first start is kept: `reconcile()` looks for the post from then on.
     */
    private function startStep(PostTarget $target, Step $step, int $seq, PublishAttempt $attempt, ?PublishStep $row): PublishStep
    {
        if ($row === null) {
            return PublishStep::query()->create([
                'team_id' => $target->team_id,
                'post_target_id' => $target->id,
                'step_key' => $step->key,
                'seq' => $seq,
                'repeatable' => $step->repeatable,
                'status' => PublishStep::STARTED,
                'attempt_no' => $attempt->attempt_no,
                'started_at' => now(),
            ]);
        }

        $row->forceFill([
            'status' => PublishStep::STARTED,
            'seq' => $seq,
            'repeatable' => $step->repeatable,
            'attempt_no' => $attempt->attempt_no,
            'started_at' => $row->status === PublishStep::STARTED ? $row->started_at : now(),
            'finished_at' => null,
        ])->save();

        return $row;
    }

    /**
     * Record how the active step ended when the connector threw. An answer
     * from the platform means the step did not happen. No answer on a
     * non-repeatable step (timeout, 5xx) leaves it `started`: the next run
     * reconciles instead of repeating it.
     */
    private function closeStep(ConnectorException $e): void
    {
        if ($this->activeStep === null || $this->activeStepDefinition === null) {
            return;
        }

        if ($this->activeStepDefinition->repeatable || $e->kind !== ErrorKind::Transient) {
            $this->activeStep->forceFill(['status' => PublishStep::FAILED, 'finished_at' => now()])->save();
        }
    }

    /**
     * The connector found that something an earlier step made on the
     * platform is gone (an upload session, a prepared container): cut the
     * checkpoint back to that step and run the plan again from there.
     *
     * Never done when a step in that range may have created the public
     * post, and only `maxPlanRestarts` times in a row. When it cannot be
     * done the connector's failure stands as it is; when the budget is used
     * up the target fails with a clean checkpoint, so "Retry" starts the
     * upload again instead of asking about the dead one.
     */
    private function restart(PostTarget $target, Channel $channel, string $leaseToken, PublishAttempt $attempt, RestartPlan $e): void
    {
        $keys = array_map(fn (Step $step) => $step->key, $this->activePlan->steps ?? []);
        $from = array_search($e->fromStep, $keys, true);
        $discard = $from === false ? [] : array_slice($keys, $from);

        $rows = PublishStep::query()->where('post_target_id', $target->id)->whereIn('step_key', $discard)->get();

        $unsafe = $rows->contains(fn (PublishStep $row) => ! $row->repeatable && $row->status !== PublishStep::FAILED);

        // An unknown step, a step after the one that failed, or a step that may have posted: no restart.
        if ($this->activeStep === null || ! in_array($this->activeStep->step_key, $discard, true) || $unsafe) {
            $this->closeStep($e);
            $this->classify($target, $channel, $leaseToken, $attempt, $e);

            return;
        }

        try {
            $this->heartbeat($target, $leaseToken);
        } catch (LostLease) {
            $this->closeAttempt($attempt, PublishAttempt::LOST_LEASE);

            return;
        }

        PublishStep::query()->whereIn('id', $rows->modelKeys())->delete();
        $this->activeStep = $this->activeStepDefinition = null;

        $lastFailure = (int) PublishAttempt::query()->where('post_target_id', $target->id)->where('outcome', PublishAttempt::FAILED)->max('attempt_no');

        $restarts = PublishAttempt::query()
            ->where('post_target_id', $target->id)
            ->where('outcome', PublishAttempt::RESTARTED)
            ->where('attempt_no', '>', $lastFailure)
            ->count();

        if ($restarts >= PublishingPolicy::maxPlanRestarts()) {
            $this->fail($target, $leaseToken, $attempt, PublishErrorClass::Retry, 'platform_unavailable', $e->getMessage(), $e->kind->value, $e, ['restarts' => $restarts]);

            return;
        }

        $updated = $this->guarded($target, $leaseToken, PostTargetStatus::Publishing, [
            'status' => PostTargetStatus::Retrying->value,
            'due_at' => now()->addSeconds(PublishingPolicy::planRestartDelay()),
            'processing_since' => null,
            'lease_token' => null,
            'lease_expires_at' => null,
            'error_class' => PublishErrorClass::Retry->value,
            'error_code' => 'platform_unavailable',
            'error_message' => $this->platformName($target)." closed the upload before it was finished. We're sending it again.",
            'error_detail' => json_encode($this->detail($e, ['restarts' => $restarts + 1, 'restart_from' => $e->fromStep])),
        ]);

        $this->closeAttempt($attempt, $updated ? PublishAttempt::RESTARTED : PublishAttempt::LOST_LEASE, $e);
        $this->settle->handle($target->post_id);
    }

    /**
     * The platform is still processing: come back later, without holding a worker.
     */
    private function wait(PostTarget $target, string $leaseToken, PublishAttempt $attempt, ?PublishStep $row, int $seconds, Channel $channel, ?CarbonImmutable $since = null): void
    {
        $since ??= $target->processing_since ?? now();

        if ($since->diffInSeconds(now(), true) > PublishingPolicy::maxProcessingWait($target->platform)) {
            $row?->forceFill(['status' => PublishStep::FAILED, 'finished_at' => now()])->save();

            $this->fail($target, $leaseToken, $attempt, PublishErrorClass::Retry, 'media_processing_timeout',
                $this->platformName($target)." took too long to process the media for {$channel->name}.", 'transient');

            return;
        }

        $row?->forceFill(['status' => PublishStep::WAITING])->save();

        $updated = $this->guarded($target, $leaseToken, PostTargetStatus::Publishing, [
            'status' => PostTargetStatus::Processing->value,
            'due_at' => now()->addSeconds(max(1, $seconds)),
            'processing_since' => $since,
            'lease_token' => null,
            'lease_expires_at' => null,
        ]);

        $this->closeAttempt($attempt, $updated ? PublishAttempt::WAITING : PublishAttempt::LOST_LEASE);

        if ($updated) {
            // A hint to look again on the second (a Threads container takes a few
            // seconds); the dispatcher's minute is the safety net.
            $at = now()->addSeconds(max(1, $seconds));
            rescue(fn () => DispatchChannelTargetsJob::dispatch($channel->id, $target->platform)->delay($at));
        }
    }

    private static function secondsSince(CarbonImmutable $at): int
    {
        return (int) $at->diffInSeconds(CarbonImmutable::now(), true);
    }

    private function published(PostTarget $target, string $leaseToken, PublishAttempt $attempt, string $externalId, ?string $url): void
    {
        $updated = $this->guarded($target, $leaseToken, PostTargetStatus::Publishing, [
            'status' => PostTargetStatus::Published->value,
            'external_id' => $externalId,
            'external_url' => $url,
            'published_at' => now(),
            'due_at' => null,
            'hold_reason' => null,
            'held_at' => null,
            'processing_since' => null,
            'lease_token' => null,
            'lease_expires_at' => null,
            'error_class' => null,
            'error_code' => null,
            'error_message' => null,
            'error_detail' => null,
            'notified_at' => null,
        ]);

        if (! $updated) {
            $this->closeAttempt($attempt, PublishAttempt::LOST_LEASE);

            return;
        }

        $this->closeAttempt($attempt, PublishAttempt::PUBLISHED);

        Channel::query()->whereKey($target->channel_id)->update(['last_published_at' => now()]);

        DB::afterCommit(fn () => event(new PostTargetPublished($target->id, $target->post_id, $target->team_id)));

        // The composer's "after it is published": a first comment, a repost, a delete later.
        // Whatever goes wrong there, the post is out and stays published.
        DB::afterCommit(fn () => rescue(fn () => $this->afterPublish->handle($target->id)));

        $this->settle->handle($target->post_id);
    }

    /**
     * Decide what a connector's failure means for the target.
     */
    private function classify(PostTarget $target, Channel $channel, string $leaseToken, PublishAttempt $attempt, ConnectorException $e): void
    {
        $platform = $this->platformName($target);

        switch ($e->kind) {
            case ErrorKind::Transient:
                $attempts = $target->attempts + 1;

                if ($attempts >= PublishingPolicy::maxAttempts()) {
                    $this->fail($target, $leaseToken, $attempt, PublishErrorClass::Retry, $e->httpStatus === null ? 'network_timeout' : 'platform_unavailable',
                        "We tried {$attempts} times and {$platform} still didn't accept it.", $e->kind->value, $e, ['attempts' => $attempts]);

                    return;
                }

                $this->retry($target, $leaseToken, $attempt, PublishingPolicy::nextAttemptAt($attempts), $e->httpStatus === null ? 'network_timeout' : 'platform_unavailable',
                    "{$platform} isn't responding right now. We'll try again shortly.", $e, ['attempts' => $attempts]);

                return;

            case ErrorKind::RateLimited:
                $since = CarbonImmutable::parse($target->error_detail['rate_limited_since'] ?? now());
                $until = CarbonImmutable::now()->addSeconds(PublishingPolicy::rateLimitWait($e->retryAfter));

                if ($since->diffInSeconds($until, true) > PublishingPolicy::rateLimitMaxWait()) {
                    $this->fail($target, $leaseToken, $attempt, PublishErrorClass::Retry, 'platform_rate_limited',
                        "{$platform} kept limiting this account for a day. Try again later.", $e->kind->value, $e);

                    return;
                }

                Channel::query()->whereKey($channel->id)->update(['rate_limited_until' => $until]);

                $this->retry($target, $leaseToken, $attempt, $until, 'platform_rate_limited',
                    "{$platform} is limiting this account. We'll try again automatically.", $e, ['rate_limited_since' => $since->toIso8601String()]);

                return;

            case ErrorKind::Auth:
                // Owner decision 6: the channel needs a reconnect, the post waits for it.
                $channel->refresh()->markReconnectRequired($e->reason ?? 'token_revoked', $e->getMessage());

                $held = $this->holds->hold($target, HoldReason::ChannelReconnectRequired, from: PostTargetStatus::Publishing, leaseToken: $leaseToken);
                $this->closeAttempt($attempt, $held ? PublishAttempt::HELD : PublishAttempt::LOST_LEASE, $e);
                $this->settle->handle($target->post_id);

                return;

            case ErrorKind::AppCredentials:
                $held = $this->holds->hold($target, HoldReason::AppCredentials, CarbonImmutable::now()->addSeconds(PublishingPolicy::appCredentialsRecheck()), PostTargetStatus::Publishing, $leaseToken);
                $this->closeAttempt($attempt, $held ? PublishAttempt::HELD : PublishAttempt::LOST_LEASE, $e);
                $this->settle->handle($target->post_id);

                return;

            case ErrorKind::Unsupported:
                if ($e->reason === 'connector_disabled') {
                    $held = $this->holds->hold($target, HoldReason::ConnectorDisabled, from: PostTargetStatus::Publishing, leaseToken: $leaseToken);
                    $this->closeAttempt($attempt, $held ? PublishAttempt::HELD : PublishAttempt::LOST_LEASE, $e);
                    $this->settle->handle($target->post_id);

                    return;
                }

                $this->fail($target, $leaseToken, $attempt, PublishErrorClass::UserError, 'feature_not_available', $e->getMessage(), $e->kind->value, $e);

                return;

            case ErrorKind::Permanent:
            case ErrorKind::InvalidInput:
                $this->fail($target, $leaseToken, $attempt, PublishErrorClass::UserError, self::userErrorCode($e->reason), $e->getMessage(), $e->kind->value, $e);

                return;

            default:
                $this->internal($target, $leaseToken, $attempt, $e);
        }
    }

    /**
     * An error of our own: tried twice, then failed.
     */
    private function internal(PostTarget $target, string $leaseToken, PublishAttempt $attempt, Throwable $e): void
    {
        $attempts = $target->attempts + 1;

        if ($attempts >= PublishingPolicy::internalMaxAttempts()) {
            $this->fail($target, $leaseToken, $attempt, PublishErrorClass::Retry, 'internal_error',
                'Something went wrong on our side while publishing this post. Try again.', 'internal', detail: ['attempts' => $attempts]);

            return;
        }

        $this->retry($target, $leaseToken, $attempt, PublishingPolicy::nextAttemptAt($attempts), 'internal_error',
            "Something went wrong on our side. We'll try again shortly.", null, ['attempts' => $attempts], 'internal');
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function retry(PostTarget $target, string $leaseToken, PublishAttempt $attempt, CarbonImmutable $at, string $code, string $message, ?ConnectorException $e, array $detail = [], ?string $kind = null): void
    {
        $attempts = $detail['attempts'] ?? $target->attempts;
        unset($detail['attempts']);

        $updated = $this->guarded($target, $leaseToken, PostTargetStatus::Publishing, [
            'status' => PostTargetStatus::Retrying->value,
            'due_at' => $at,
            'attempts' => $attempts,
            'lease_token' => null,
            'lease_expires_at' => null,
            'error_class' => PublishErrorClass::Retry->value,
            'error_code' => $code,
            'error_message' => $message,
            'error_detail' => json_encode($this->detail($e, $detail)),
        ]);

        $this->closeAttempt($attempt, $updated ? PublishAttempt::RETRY : PublishAttempt::LOST_LEASE, $e, $kind, $code);
        $this->settle->handle($target->post_id);
    }

    /**
     * The end of the road: nothing more is tried by itself.
     *
     * @param  array<string, mixed>  $detail
     */
    private function fail(PostTarget $target, string $leaseToken, PublishAttempt $attempt, PublishErrorClass $class, string $code, string $message, string $kind, ?ConnectorException $e = null, array $detail = []): void
    {
        $attempts = $detail['attempts'] ?? $target->attempts;
        unset($detail['attempts']);

        $updated = $this->guarded($target, $leaseToken, PostTargetStatus::Publishing, [
            'status' => PostTargetStatus::Failed->value,
            'due_at' => null,
            'attempts' => $attempts,
            'processing_since' => null,
            'lease_token' => null,
            'lease_expires_at' => null,
            'error_class' => $class->value,
            'error_code' => $code,
            'error_message' => $message,
            'error_detail' => json_encode($this->detail($e, $detail)),
        ]);

        if (! $updated) {
            $this->closeAttempt($attempt, PublishAttempt::LOST_LEASE, $e, $kind, $code);

            return;
        }

        $this->closeAttempt($attempt, PublishAttempt::FAILED, $e, $kind, $code, $message);

        DB::afterCommit(fn () => event(new PostTargetFailed($target->id, $target->post_id, $target->team_id)));

        $this->notifyFailure($target);
        $this->settle->handle($target->post_id);
    }

    /**
     * Tell the author once per post and incident: not for every channel
     * that fails after the first, and never for a retry still running.
     */
    private function notifyFailure(PostTarget $target): void
    {
        $author = $target->post->author;

        $already = PostTarget::query()
            ->where('post_id', $target->post_id)
            ->where('status', PostTargetStatus::Failed->value)
            ->whereNotNull('notified_at')
            ->exists();

        $target->forceFill(['notified_at' => now()])->save();

        if ($author !== null && ! $already) {
            DB::afterCommit(fn () => $author->notify(new PostFailedNotification($target->post, $target)));
        }
    }

    /**
     * Things that make publishing pointless right now. The target goes
     * back to `scheduled` with the reason, without using an attempt.
     */
    private function heldBeforeStart(PostTarget $target, Channel $channel, string $leaseToken): bool
    {
        $reason = $this->holds->reasonFor($channel);

        if ($reason !== null) {
            $this->holds->hold($target, $reason, leaseToken: $leaseToken);

            return true;
        }

        if ($channel->rate_limited_until !== null && $channel->rate_limited_until->isFuture()) {
            $this->holds->hold($target, HoldReason::RateLimited, CarbonImmutable::instance($channel->rate_limited_until), leaseToken: $leaseToken);

            return true;
        }

        // What follows is about a target that has not reached the platform yet. One a
        // platform is already working on (processing media, an upload half done) goes on.
        if ($target->processing_since !== null) {
            return false;
        }

        // The plan was downgraded after this was scheduled: it waits for the plan to have room.
        if ($this->plan->exceedsAllowance($target)) {
            $this->holds->hold($target, HoldReason::PlanPostLimit, leaseToken: $leaseToken);

            return true;
        }

        if (! $target->post->livemode || $this->underWay($target)) {
            return false;
        }

        // The gap after the channel's last post, and its caps per hour and per day.
        $wait = $this->pacing->waitFor($target, $channel);

        if ($wait !== null) {
            $this->holds->hold($target, $wait['reason'], $wait['until'], leaseToken: $leaseToken);

            if ($wait['reason']->isBrief()) {
                // A hint to come back on the second; the dispatcher's minute is the safety net.
                $until = $wait['until'];
                rescue(fn () => DispatchChannelTargetsJob::dispatch($channel->id)->delay($until));
            }

            return true;
        }

        return false;
    }

    /**
     * Whether an earlier run already did something on the platform for
     * this target (a file uploaded, a container made) that a new run goes on from.
     */
    private function underWay(PostTarget $target): bool
    {
        return PublishStep::query()
            ->where('post_target_id', $target->id)
            ->whereIn('status', [PublishStep::STARTED, PublishStep::SUCCEEDED, PublishStep::WAITING])
            ->exists();
    }

    /**
     * This run is done with the channel: wake the target that has waited
     * for it longest, at the moment the gap after the last post allows.
     * Only a hint: a target nobody wakes looks again by itself.
     */
    private function wakeNext(Channel $channel): void
    {
        $next = PostTarget::query()
            ->held()
            ->where('channel_id', $channel->id)
            ->where('hold_reason', HoldReason::ChannelBusy->value)
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->first(['id']);

        if ($next === null) {
            return;
        }

        $at = CarbonImmutable::now();
        $gap = PublishingPolicy::minGap($channel->platform);
        $last = $gap > 0 ? DB::table('channels')->where('id', $channel->id)->value('last_published_at') : null;

        if ($last !== null && ($after = CarbonImmutable::parse((string) $last)->addSeconds($gap))->isAfter($at)) {
            $at = $after;
        }

        $woken = PostTarget::query()
            ->whereKey($next->id)
            ->where('status', PostTargetStatus::Scheduled->value)
            ->where('hold_reason', HoldReason::ChannelBusy->value)
            ->where('due_at', '>', $at)
            ->update(['due_at' => $at]);

        if ($woken === 1) {
            DispatchChannelTargetsJob::dispatch($channel->id)->delay($at);
        }
    }

    /**
     * The post was deleted or the channel disconnected after the claim:
     * give the target back as a draft.
     */
    private function abandon(PostTarget $target, string $leaseToken): void
    {
        $released = $this->guarded($target, $leaseToken, PostTargetStatus::Queued, [
            'status' => PostTargetStatus::Scheduled->value,
            'lease_token' => null,
            'lease_expires_at' => null,
        ]);

        if ($released) {
            $this->toDraft->handle($target->post->team, [$target]);
            $this->settle->handle($target->post_id);
        }
    }

    /**
     * Extend the lease. Throws when it is no longer ours: another worker
     * has the target, and this one must stop without writing anything.
     *
     * @throws LostLease
     */
    private function heartbeat(PostTarget $target, string $leaseToken): void
    {
        if (! $this->guarded($target, $leaseToken, PostTargetStatus::Publishing, ['lease_expires_at' => PublishingPolicy::leaseExpiry()])) {
            throw new LostLease;
        }

        // The channel stays ours for as long as the target does.
        if ($this->channelLock !== null) {
            $this->locks->extend($target->channel_id, $this->channelLock);
        }
    }

    /**
     * An update that only lands while the lease is ours and the status is
     * what we think it is.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function guarded(PostTarget $target, string $leaseToken, PostTargetStatus $from, array $attributes): bool
    {
        $to = isset($attributes['status']) ? PostTargetStatus::from($attributes['status']) : $from;

        if ($to !== $from && ! $from->canTransitionTo($to)) {
            throw new LogicException("A target cannot move from {$from->value} to {$to->value}.");
        }

        $updated = PostTarget::query()
            ->whereKey($target->id)
            ->where('lease_token', $leaseToken)
            ->where('status', $from->value)
            ->update([...$attributes, 'updated_at' => now()]);

        if ($updated === 1) {
            // The row as it is now, without reloading the relations.
            $target->setRawAttributes(PostTarget::query()->findOrFail($target->id)->getAttributes(), true);
        }

        return $updated === 1;
    }

    private function openAttempt(PostTarget $target): PublishAttempt
    {
        $trigger = match (true) {
            PublishStep::query()->where('post_target_id', $target->id)->where('status', PublishStep::STARTED)->exists() => 'recovery',
            $target->processing_since !== null => 'poll',
            $target->attempts > 0 => 'retry_auto',
            default => 'schedule',
        };

        return PublishAttempt::query()->create([
            'team_id' => $target->team_id,
            'post_target_id' => $target->id,
            'attempt_no' => (int) PublishAttempt::query()->where('post_target_id', $target->id)->max('attempt_no') + 1,
            'trigger' => $trigger,
            'worker' => Str::limit((gethostname() ?: 'worker').':'.getmypid(), 190, ''),
            'started_at' => now(),
        ]);
    }

    private function closeAttempt(PublishAttempt $attempt, string $outcome, ?ConnectorException $e = null, ?string $kind = null, ?string $code = null, ?string $message = null): void
    {
        $attempt->forceFill([
            'outcome' => $outcome,
            'error_kind' => $kind ?? $e?->kind->value,
            'error_code' => $code ?? $e?->reason,
            'error_message' => $message ?? $e?->getMessage(),
            'http_status' => $e?->httpStatus,
            'finished_at' => now(),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function detail(?ConnectorException $e, array $extra = []): array
    {
        return [
            'platform_code' => $e?->reason,
            'platform_message' => $e?->getMessage(),
            'http_status' => $e?->httpStatus,
            'occurred_at' => now()->toIso8601String(),
            ...$extra,
        ];
    }

    private function platformName(PostTarget $target): string
    {
        return $this->registry->has($target->platform)
            ? $this->registry->get($target->platform)->manifest()->definition->name
            : Str::headline($target->platform);
    }

    /**
     * A connector's reason as a code of docs/API.md section 2.4.
     */
    private static function userErrorCode(?string $reason): string
    {
        return in_array($reason, ['media_rejected', 'duplicate_content', 'destination_not_found', 'account_restricted', 'feature_not_available'], true)
            ? $reason
            : 'content_rejected';
    }
}
