<?php

namespace App\Flows;

use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Source;
use App\Models\SourceItem;

/**
 * Flows, runs and feeds as the Flows page reads them
 * (resources/js/features/flows/types.ts).
 */
final class FlowPresenter
{
    /**
     * @param  array{id: int, name: string, stand_in: bool}|null  $actor  Who the flow acts as (FlowActor::present).
     * @return array<string, mixed>
     */
    public static function flow(Flow $flow, int $runsThisWeek = 0, bool $withSecret = false, ?array $actor = null): array
    {
        return [
            'id' => $flow->id,
            'name' => $flow->name,
            'status' => $flow->status->value,
            'recipe_key' => $flow->recipe_key,
            'trigger' => ['type' => $flow->trigger_type->value, 'config' => (object) ($flow->trigger_config ?? [])],
            'conditions' => $flow->conditions ?? [],
            'actions' => $flow->actions,
            'needs_inbox' => $flow->needsInbox(),
            'run_count' => $flow->run_count,
            'runs_this_week' => $runsThisWeek,
            'last_run_at' => $flow->last_run_at?->toIso8601String(),
            'last_run_status' => $flow->last_run_status === null ? null : RunStatus::from($flow->last_run_status)->publicValue(),
            'paused_reason' => $flow->paused_reason,
            // The member it writes posts and answers people as; `stand_in` when the one it was given left.
            'acts_as' => $actor,
            // Signs the "Call a webhook" action. Only for who may manage flows.
            'signing_secret' => $withSecret ? $flow->signing_secret : null,
            'created_at' => $flow->created_at?->toIso8601String(),
            'updated_at' => $flow->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function run(FlowRun $run): array
    {
        $steps = [];

        foreach ($run->actions as $index => $action) {
            $state = $run->steps[$index] ?? [];

            $steps[] = [
                'index' => $index,
                'type' => $action['type'] ?? null,
                'status' => (string) ($state['status'] ?? 'pending'),
                'output' => (object) ($state['output'] ?? []),
                'error' => $state['error'] ?? null,
                'wait_until' => ($state['status'] ?? null) === 'waiting' ? ($state['wait_until'] ?? null) : null,
                'started_at' => $state['started_at'] ?? null,
                'finished_at' => $state['finished_at'] ?? null,
            ];
        }

        return [
            'id' => $run->id,
            'flow_id' => $run->flow_id,
            'status' => $run->status->publicValue(),
            'waiting' => $run->status === RunStatus::Waiting,
            // Written while every place of the hour was taken: it runs when one frees up (`resume_at`).
            'held' => ! $run->status->isFinished() && $run->admitted_at === null && ! $run->is_test,
            // Started with "Test run": `dry` when nothing was sent, and what it was run with.
            'test' => $run->is_test ? [
                'dry' => $run->dry_run,
                'from' => $run->context['test']['from'] ?? TestTriggers::SAMPLE,
                'unmet_condition' => $run->context['test']['unmet_condition'] ?? null,
            ] : null,
            'retries' => $run->retries,
            'trigger' => [
                'type' => $run->context['type'] ?? null,
                'summary' => $run->context['summary'] ?? '',
            ],
            'steps' => $steps,
            'error' => $run->error,
            'resume_at' => $run->resume_at?->toIso8601String(),
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }

    /**
     * A run as webhook endpoints get it: `data.flow_run` of
     * `flow_run.succeeded` and `flow_run.failed` (docs/API.md section 5.2).
     *
     * @return array<string, mixed>
     */
    public static function webhook(FlowRun $run): array
    {
        $steps = [];

        foreach ($run->actions as $index => $action) {
            $state = $run->steps[$index] ?? [];
            $output = (array) ($state['output'] ?? []);

            $steps[] = [
                'index' => $index,
                'type' => $action['type'] ?? null,
                'status' => (string) ($state['status'] ?? 'pending'),
                'output' => $output === [] ? null : $output,
                'error' => $state['error'] ?? null,
            ];
        }

        return [
            'id' => $run->id,
            'flow_id' => $run->flow_id,
            'status' => $run->status->value,
            'trigger' => [
                'type' => $run->context['type'] ?? null,
                'summary' => $run->context['summary'] ?? '',
            ],
            'steps' => $steps,
            'started_at' => $run->started_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'finished_at' => $run->finished_at?->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * @param  list<string>  $usedBy  Names of the flows that listen to the feed.
     * @return array<string, mixed>
     */
    public static function source(Source $source, array $usedBy = []): array
    {
        return [
            'id' => $source->id,
            'url' => $source->url,
            'title' => $source->title ?? $source->url,
            'site_url' => $source->site_url,
            'status' => $source->status,
            'interval_minutes' => intdiv($source->poll_interval_seconds, 60),
            'last_checked_at' => $source->last_polled_at?->toIso8601String(),
            'next_check_at' => $source->next_poll_at?->toIso8601String(),
            'last_item_at' => $source->last_item_at?->toIso8601String(),
            'error' => $source->last_error,
            'used_by' => $usedBy,
            'items' => $source->relationLoaded('items')
                ? $source->items->map(fn (SourceItem $item) => [
                    'id' => $item->id,
                    'title' => $item->title ?? $item->url ?? 'Untitled',
                    'url' => $item->url,
                    'image_url' => $item->image_url,
                    'published_at' => $item->published_at?->toIso8601String(),
                ])->values()->all()
                : [],
            'created_at' => $source->created_at?->toIso8601String(),
        ];
    }
}
