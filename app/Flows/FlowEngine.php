<?php

namespace App\Flows;

use App\Jobs\RunFlowJob;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The front door of Flows: something happened (a feed has a new item, a
 * post went out or failed, a message arrived), and every active flow of
 * the workspace that listens for it gets a run.
 *
 * The run is written first and carried out afterwards (FlowRunner), so
 * what triggers a flow never waits for the flow, and nothing is lost when
 * a worker dies. Every run is recorded, the ones that were held back too:
 *
 * - one run per flow and trigger (`flow_id` + `trigger_key` is unique);
 * - a flow is never set off by its own work, and a chain of flows stops
 *   after a few steps (loop protection);
 * - at most so many runs per flow per hour: a run for a new feed item
 *   that finds the hour full waits for a free place (HourlyLimit), every
 *   other kind of run is skipped;
 * - one automatic reply per person per flow per day;
 * - conditions that do not hold.
 */
class FlowEngine
{
    public function __construct(private FlowRunner $runner) {}

    /**
     * @return list<FlowRun> The runs that were written, skipped ones included.
     */
    public function fire(Team $team, TriggerContext $context): array
    {
        $flows = Flow::query()
            ->where('team_id', $team->id)
            ->where('status', FlowStatus::Active->value)
            ->where('trigger_type', $context->type->value)
            ->orderBy('created_at')
            ->get();

        $runs = [];

        foreach ($flows as $flow) {
            if (! self::listensFor($flow, $context)) {
                continue;
            }

            $run = $this->start($flow->setRelation('team', $team), $context);

            if ($run !== null) {
                $runs[] = $run;
            }
        }

        return $runs;
    }

    /**
     * Whether the trigger of a flow is about this event: its feed, one of
     * its channels, one of its keywords.
     */
    public static function listensFor(Flow $flow, TriggerContext $context): bool
    {
        $config = $flow->trigger_config ?? [];

        if ($context->type === TriggerType::SourceItemFound) {
            return ($config['source_id'] ?? null) === $context->fact('source_id');
        }

        $channels = (array) ($config['channel_ids'] ?? []);

        if ($channels !== [] && ! in_array($context->fact('channel_id'), $channels, true)) {
            return false;
        }

        if ($context->type !== TriggerType::MessageKeywordMatched) {
            return true;
        }

        if (! in_array($context->fact('kind'), (array) ($config['kinds'] ?? []), true)) {
            return false;
        }

        $text = Str::lower((string) $context->fact('text'));
        $hits = array_filter((array) ($config['keywords'] ?? []), fn ($keyword) => is_string($keyword) && $keyword !== '' && str_contains($text, Str::lower($keyword)));

        return ($config['match'] ?? 'any') === 'all'
            ? count($hits) === count((array) ($config['keywords'] ?? [])) && $hits !== []
            : $hits !== [];
    }

    /**
     * A "Test run": one run of the flow, started by a member, for a
     * trigger from TestTriggers. It is marked as a test, takes no place
     * under the hourly limit and is never counted on the flow.
     *
     * A dry run is carried out right here and only says what each action
     * would do. A real one is handed to a worker like any run.
     *
     * @param  string  $from  Where the trigger came from: `recent`, `latest` or `sample`.
     */
    public function test(Flow $flow, TriggerContext $context, string $from, bool $dryRun): FlowRun
    {
        // Conditions are part of what is being tested; the other rails are about real traffic.
        $unmet = Conditions::firstFailure($flow->conditions ?? [], $context, $flow->team);

        $run = $this->newRun($flow, $context);
        $run->forceFill([
            'is_test' => true,
            'dry_run' => $dryRun,
            'depth' => 0,
            'context' => [...$context->toArray(), 'test' => ['from' => $from, 'unmet_condition' => $unmet]],
            'admitted_at' => CarbonImmutable::now(),
            'resume_at' => CarbonImmutable::now(),
        ])->save();

        if ($dryRun) {
            return $this->runner->run($run->id) ?? $run->refresh();
        }

        if ($unmet !== null) {
            return $this->runner->finish($run, RunStatus::Skipped, $unmet);
        }

        RunFlowJob::dispatch($run->id)->afterCommit();

        return $run;
    }

    /**
     * Write the run of one flow for one trigger, and hand it to a worker
     * unless a safety rail holds it back.
     */
    private function start(Flow $flow, TriggerContext $context): ?FlowRun
    {
        $skip = $this->reasonToSkip($flow, $context);
        // Every place of this hour is taken: a feed item waits for the next one instead of being lost.
        $held = $skip === null && (HourlyLimit::isFull($flow->id)
            || ($context->type === TriggerType::SourceItemFound && HourlyLimit::hasWaiting($flow->id)));

        if ($held && $context->type !== TriggerType::SourceItemFound) {
            $limit = HourlyLimit::limit();
            $skip = "This flow already ran {$limit} times in the last hour, which is the most a flow may run.";
            $held = false;
        }

        $run = $this->newRun($flow, $context);
        $run->forceFill([
            'admitted_at' => $skip === null && ! $held ? CarbonImmutable::now() : null,
            'resume_at' => match (true) {
                $skip !== null => null,
                $held => HourlyLimit::freeAt($flow->id),
                default => CarbonImmutable::now(),
            },
        ]);

        try {
            // In a transaction of its own: a refused insert must not spoil the caller's.
            DB::transaction(fn () => $run->save());
        } catch (UniqueConstraintViolationException) {
            // This flow already has a run for this trigger.
            return null;
        }

        if ($skip !== null) {
            return $this->runner->finish($run, RunStatus::Skipped, $skip);
        }

        // A hint for a worker; `flows:run` picks the run up if the job is lost,
        // and when the time of a run that waits for a place has come.
        if (! $held) {
            RunFlowJob::dispatch($run->id)->afterCommit();
        }

        return $run;
    }

    private function newRun(Flow $flow, TriggerContext $context): FlowRun
    {
        $run = new FlowRun;
        $run->forceFill([
            'team_id' => $flow->team_id,
            'flow_id' => $flow->id,
            'flow_version' => $flow->version,
            'trigger_key' => $context->key,
            'subject_key' => $context->subjectKey,
            'depth' => $context->depth(),
            'status' => RunStatus::Pending,
            'context' => $context->toArray(),
            'actions' => $flow->actions,
            'steps' => array_map(fn (array $action) => ['type' => $action['type'] ?? null, 'status' => 'pending'], $flow->actions),
            'current_step' => 0,
        ]);

        return $run;
    }

    private function reasonToSkip(Flow $flow, TriggerContext $context): ?string
    {
        if (in_array($flow->id, $context->chain, true)) {
            return 'Loop protection: this was the work of this same flow, so it did not run again.';
        }

        if ($context->depth() >= (int) config('flows.max_depth')) {
            return 'Loop protection: this was already the work of '.$context->depth().' flows in a row.';
        }

        if ($context->subjectKey !== null && self::repliesToPeople($flow)) {
            $hours = (int) config('flows.reply_cooldown_hours');

            $replied = FlowRun::query()
                ->where('flow_id', $flow->id)
                ->where('subject_key', $context->subjectKey)
                ->where('is_test', false)
                ->where('created_at', '>=', now()->subHours($hours))
                ->where('status', '!=', RunStatus::Skipped->value)
                ->exists();

            if ($replied) {
                return "This flow already answered this person in the last {$hours} hours.";
            }
        }

        return Conditions::firstFailure($flow->conditions ?? [], $context, $flow->team);
    }

    private static function repliesToPeople(Flow $flow): bool
    {
        foreach ($flow->actionTypes() as $type) {
            if ($type->needsInbox()) {
                return true;
            }
        }

        return false;
    }
}
