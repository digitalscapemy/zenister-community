<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Flows\DeleteFlow;
use App\Actions\Flows\DisableFlow;
use App\Actions\Flows\EnableFlow;
use App\Actions\Flows\SaveFlow;
use App\Api\ApiContext;
use App\Api\Input;
use App\Api\Pagination\CursorPaginator;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Api\Resources\FlowResource;
use App\Flows\FlowStatus;
use App\Flows\RunStatus;
use App\Flows\TriggerType;
use App\Models\Flow;
use App\Models\FlowRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Flows (docs/API.md section 4.12): "when this happens, and these
 * conditions hold, do that". Everything goes through App\Actions\Flows, as
 * on the Flows screen; what a trigger, a condition and an action take is
 * decided by App\Flows\FlowRules.
 *
 * A flow acts for real (it writes posts, answers people, calls addresses):
 * a test key reads flows and never changes them.
 */
class FlowController extends ApiController
{
    private const SHAPE = [
        'name' => true,
        'trigger' => ['type' => true, 'config' => Input::ANY],
        'conditions' => Input::ANY,
        'actions' => Input::ANY,
    ];

    /** `status` of a run as the API names it => `flow_runs.status`. */
    private const RUN_STATUSES = [
        'running' => [RunStatus::Pending, RunStatus::Running, RunStatus::Waiting],
        'succeeded' => [RunStatus::Succeeded],
        'failed' => [RunStatus::Failed],
        'skipped' => [RunStatus::Skipped],
    ];

    /**
     * E50 · `GET /flows`. Sort: `name` (fixed).
     */
    public function index(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            'enabled' => ['sometimes', 'in:true,false,1,0'],
            'trigger_type' => ['sometimes', 'string'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $triggers = Input::oneOf('trigger_type', $query['trigger_type'] ?? null, array_column(TriggerType::cases(), 'value'));
        $enabled = isset($query['enabled']) ? in_array($query['enabled'], ['true', '1'], true) : null;

        $flows = Flow::query()
            ->where('team_id', $context->team->id)
            ->when($triggers !== [], fn ($flows) => $flows->whereIn('trigger_type', $triggers))
            ->when($enabled === true, fn ($flows) => $flows->where('status', FlowStatus::Active->value))
            ->when($enabled === false, fn ($flows) => $flows->where('status', '!=', FlowStatus::Active->value));

        [$rows, $next] = CursorPaginator::paginate(
            $flows,
            'name',
            'id',
            false,
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            "flows|{$context->team->id}|".json_encode([$triggers, $enabled]),
            fn (Flow $flow) => $flow->name,
            fn (Flow $flow) => $flow->id,
        );

        return $this->page(array_values($rows->map(fn (Flow $flow) => FlowResource::flow($flow))->all()), $next);
    }

    /**
     * E51 · `POST /flows`. A new flow is switched off unless `enabled` is
     * true; then it must also fit the plan's active flows, or nothing is
     * created.
     */
    public function store(Request $request, SaveFlow $save, EnableFlow $enable, DeleteFlow $delete): JsonResponse
    {
        $body = Input::body($request, [...self::SHAPE, 'enabled' => true]);

        Validator::make($body, [...self::rules(true), 'enabled' => ['sometimes', 'boolean']])->validate();

        $context = $this->context($request);
        $context->requireLive('create a flow: flows act for real');

        $flow = $save->handle($context->actor, $context->team, FlowResource::input(array_diff_key($body, ['enabled' => true])));
        $flow->setRelation('team', $context->team);

        if (($body['enabled'] ?? false) === true) {
            try {
                $flow = $enable->handle($context->actor, $flow);
            } catch (\Throwable $e) {
                // The request failed as a whole: the flow that could not be switched on does not stay behind.
                $delete->handle($context->actor, $flow);

                throw $e;
            }
        }

        return response()->json(FlowResource::flow($flow), Response::HTTP_CREATED);
    }

    /**
     * E52 · `GET /flows/{flow_id}`.
     */
    public function show(Request $request): JsonResponse
    {
        Input::query($request, []);

        return response()->json(FlowResource::flow($this->find($request, $this->context($request))));
    }

    /**
     * E53 · `PATCH /flows/{flow_id}`: `name`, `trigger`, `conditions`,
     * `actions`; each one that is sent replaces its whole value. Runs that
     * already started keep the actions they started with. Switching on and
     * off has its own endpoints.
     */
    public function update(Request $request, SaveFlow $save): JsonResponse
    {
        $body = Input::body($request, self::SHAPE);

        Validator::make($body, self::rules(false))->validate();

        $context = $this->context($request);
        $context->requireLive('change a flow: flows act for real');

        $flow = $this->find($request, $context);

        $flow = $save->handle($context->actor, $context->team, [...FlowResource::stored($flow), ...FlowResource::input($body)], $flow);

        return response()->json(FlowResource::flow($flow));
    }

    /**
     * E54 · `DELETE /flows/{flow_id}`. Its run history is kept for a while.
     */
    public function destroy(Request $request, DeleteFlow $action): Response
    {
        $context = $this->context($request);
        $context->requireLive('delete a flow');

        $action->handle($context->actor, $this->find($request, $context));

        return response()->noContent();
    }

    /**
     * E55 · `POST /flows/{flow_id}/enable`. Safe to repeat.
     */
    public function enable(Request $request, EnableFlow $action): JsonResponse
    {
        Input::body($request, []);

        $context = $this->context($request);
        $context->requireLive('switch a flow on: flows act for real');

        return response()->json(FlowResource::flow($action->handle($context->actor, $this->find($request, $context))));
    }

    /**
     * E56 · `POST /flows/{flow_id}/disable`. Safe to repeat. Runs that
     * already started still finish.
     */
    public function disable(Request $request, DisableFlow $action): JsonResponse
    {
        Input::body($request, []);

        $context = $this->context($request);
        $context->requireLive('switch a flow off');

        return response()->json(FlowResource::flow($action->handle($context->actor, $this->find($request, $context))));
    }

    /**
     * E57 · `GET /flows/{flow_id}/runs`: every run, with what each step
     * did. `from` and `to` filter on `created_at`. Sort: `-created_at` (fixed).
     */
    public function runs(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            'status' => ['sometimes', 'string'],
            'from' => ['sometimes', 'string'],
            'to' => ['sometimes', 'string'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $flow = $this->find($request, $context);

        $statuses = [];

        foreach (Input::oneOf('status', $query['status'] ?? null, array_keys(self::RUN_STATUSES)) as $status) {
            foreach (self::RUN_STATUSES[$status] as $stored) {
                $statuses[] = $stored->value;
            }
        }

        $from = isset($query['from']) ? Input::timestamp('from', $query['from']) : null;
        $to = isset($query['to']) ? Input::timestamp('to', $query['to']) : null;

        $runs = FlowRun::query()
            ->where('team_id', $context->team->id)
            ->where('flow_id', $flow->id)
            ->when($statuses !== [], fn ($runs) => $runs->whereIn('status', $statuses))
            ->when($from !== null, fn ($runs) => $runs->where('created_at', '>=', $from))
            ->when($to !== null, fn ($runs) => $runs->where('created_at', '<', $to));

        [$rows, $next] = CursorPaginator::paginate(
            $runs,
            'created_at',
            'id',
            true,
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            "flow_runs|{$flow->id}|".json_encode([$statuses, $query['from'] ?? null, $query['to'] ?? null]),
            fn (FlowRun $run) => $run->getRawOriginal('created_at'),
            fn (FlowRun $run) => $run->id,
        );

        return $this->page(array_values($rows->map(fn (FlowRun $run) => FlowResource::run($run))->all()), $next);
    }

    /**
     * The outer shape only. What a trigger, a condition and an action may
     * hold is checked by the flow's own rules, with the field it is in.
     *
     * @return array<string, mixed>
     */
    private static function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:120'],
            'trigger' => [$required, 'array'],
            'trigger.type' => ['required_with:trigger', 'string'],
            'trigger.config' => ['sometimes', 'nullable', 'array'],
            'conditions' => ['sometimes', 'array'],
            'conditions.*' => ['array'],
            'actions' => [$required, 'array', 'min:1'],
            'actions.*' => ['array'],
        ];
    }

    /**
     * The flow in the path, looked up inside the key's workspace.
     */
    private function find(Request $request, ApiContext $context): Flow
    {
        $id = $this->id($request, 'flow', PublicId::FLOW, 'flow');

        $flow = Flow::query()->where('team_id', $context->team->id)->find($id)
            ?? throw Problem::notFound('flow', $request->route('flow'));

        return $flow->setRelation('team', $context->team);
    }
}
