<?php

namespace App\Api\Resources;

use App\Api\ApiTime;
use App\Api\PublicId;
use App\Flows\FlowPresenter;
use App\Flows\FlowStatus;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Source;

/**
 * The Flow, FlowRun and Source objects of the public API (docs/API.md
 * sections 4.12 and 4.13), built from App\Flows\FlowPresenter. A flow's
 * trigger, conditions and actions are the app's own (App\Flows\FlowRules
 * says what each takes); this class turns the record IDs inside them into
 * public IDs and back.
 *
 * IDs live in three places: `trigger.config.source_id`, every
 * `config.channel_ids`, and the `value` of a condition of type `channel`.
 */
final class FlowResource
{
    /**
     * @return array<string, mixed>
     */
    public static function flow(Flow $flow): array
    {
        $row = FlowPresenter::flow($flow);

        return [
            'id' => PublicId::encode(PublicId::FLOW, $flow->id),
            'name' => $flow->name,
            'enabled' => $flow->status === FlowStatus::Active,
            // active | paused | errored (switched off by Zenister after runs kept failing).
            'status' => $flow->status->value,
            'trigger' => [
                'type' => $flow->trigger_type->value,
                'config' => (object) self::config($flow->trigger_config ?? [], true),
            ],
            'conditions' => array_map(fn (array $condition) => self::condition($condition, true), $flow->conditions ?? []),
            'actions' => array_map(fn (array $action) => self::action($action, true), $flow->actions),
            'needs_inbox' => $flow->needsInbox(),
            'run_count' => $flow->run_count,
            'last_run_at' => ApiTime::format($flow->last_run_at),
            'last_run_status' => $row['last_run_status'] ?? null,
            'disabled_reason' => $flow->paused_reason,
            'created_at' => ApiTime::format($flow->created_at),
            'updated_at' => ApiTime::format($flow->updated_at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function run(FlowRun $run): array
    {
        $row = FlowPresenter::run($run);

        return [
            'id' => PublicId::encode(PublicId::FLOW_RUN, $run->id),
            'flow_id' => PublicId::encode(PublicId::FLOW, $run->flow_id),
            // running | succeeded | failed | skipped (its conditions were not met).
            'status' => $row['status'],
            'trigger' => $row['trigger'],
            'steps' => array_map(fn (array $step) => [
                'index' => $step['index'],
                'type' => $step['type'],
                'status' => $step['status'],
                'output' => $step['output'],
                'error' => $step['error'],
                'started_at' => ApiTime::fromIso($step['started_at']),
                'finished_at' => ApiTime::fromIso($step['finished_at']),
            ], $row['steps']),
            'error' => $row['error'],
            'started_at' => ApiTime::format($run->started_at),
            'finished_at' => ApiTime::format($run->finished_at),
            'created_at' => ApiTime::format($run->created_at),
        ];
    }

    /**
     * @param  list<Flow>  $usedBy  The flows that listen to the feed.
     * @return array<string, mixed>
     */
    public static function source(Source $source, array $usedBy = []): array
    {
        return [
            'id' => PublicId::encode(PublicId::SOURCE, $source->id),
            'type' => $source->kind,
            'url' => $source->url,
            'title' => $source->title ?? $source->url,
            'site_url' => $source->site_url,
            'status' => $source->status,
            'check_interval_minutes' => intdiv($source->poll_interval_seconds, 60),
            'last_checked_at' => ApiTime::format($source->last_polled_at),
            'last_item_at' => ApiTime::format($source->last_item_at),
            'error' => $source->last_error,
            'used_by_flow_ids' => array_map(fn (Flow $flow) => PublicId::encode(PublicId::FLOW, $flow->id), $usedBy),
            'created_at' => ApiTime::format($source->created_at),
            'updated_at' => ApiTime::format($source->updated_at),
        ];
    }

    /**
     * What a client sent (`trigger`, `conditions`, `actions`) with its
     * public IDs turned into record IDs, as App\Actions\Flows\SaveFlow
     * takes it. An ID that is not one is left as it is: the flow's own
     * rules refuse it with the field it is in.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function input(array $input): array
    {
        if (is_array($input['trigger'] ?? null) && is_array($input['trigger']['config'] ?? null)) {
            $input['trigger']['config'] = self::config($input['trigger']['config'], false);
        }

        foreach (['conditions' => self::condition(...), 'actions' => self::action(...)] as $key => $translate) {
            if (is_array($input[$key] ?? null)) {
                $input[$key] = array_map(fn ($row) => is_array($row) ? $translate($row, false) : $row, array_values($input[$key]));
            }
        }

        return $input;
    }

    /**
     * The flow as it is stored, in the shape `input()` returns: what a
     * PATCH starts from, so fields that were not sent stay.
     *
     * @return array<string, mixed>
     */
    public static function stored(Flow $flow): array
    {
        return [
            'name' => $flow->name,
            'trigger' => ['type' => $flow->trigger_type->value, 'config' => $flow->trigger_config ?? []],
            'conditions' => $flow->conditions ?? [],
            'actions' => $flow->actions,
        ];
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private static function action(array $action, bool $out): array
    {
        if (is_array($action['config'] ?? null)) {
            $action['config'] = self::config($action['config'], $out);
        }

        if ($out) {
            $action['config'] = (object) ($action['config'] ?? []);
        }

        return $action;
    }

    /**
     * @param  array<string, mixed>  $condition
     * @return array<string, mixed>
     */
    private static function condition(array $condition, bool $out): array
    {
        if (($condition['type'] ?? null) === 'channel' && is_array($condition['value'] ?? null)) {
            $condition['value'] = self::ids(PublicId::CHANNEL, $condition['value'], $out);
        }

        return $condition;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function config(array $config, bool $out): array
    {
        if (is_array($config['channel_ids'] ?? null)) {
            $config['channel_ids'] = self::ids(PublicId::CHANNEL, $config['channel_ids'], $out);
        }

        if (is_string($config['source_id'] ?? null)) {
            $config['source_id'] = self::ids(PublicId::SOURCE, [$config['source_id']], $out)[0];
        }

        return $config;
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return list<mixed>
     */
    private static function ids(string $prefix, array $ids, bool $out): array
    {
        return array_map(fn ($id) => match (true) {
            ! is_string($id) => $id,
            $out => PublicId::encode($prefix, $id),
            default => PublicId::uuid($prefix, $id) ?? $id,
        }, array_values($ids));
    }
}
