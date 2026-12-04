<?php

namespace App\Mcp\Tools;

use App\Enums\TeamPermission;
use App\Flows\FlowPresenter;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Models\FlowRun;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetFlowRuns extends ZenisterTool
{
    protected string $name = 'get_flow_runs';

    protected string $title = 'Get flow runs';

    protected string $description = 'One flow and its newest runs: what set each run off, whether it is running, succeeded, failed or was skipped (its conditions were not met), and what every step did or why it failed.';

    protected string $scope = Scopes::FLOWS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'flow_id' => $schema->string()->description('The flow, from list_flows.')->required(),
            'limit' => $schema->integer()->description('How many runs, 1 to 30. Default 10.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'flow_id' => ['required', 'string'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:30'],
        ]);

        $context->requirePermission(TeamPermission::ViewFlows, 'see flows');

        $flow = ListFlows::find($context, $input['flow_id']);

        $runs = FlowRun::query()
            ->where('team_id', $context->team->id)
            ->where('flow_id', $flow->id)
            ->latest()
            ->latest('id')
            ->limit((int) ($input['limit'] ?? 10))
            ->get();

        $data = array_values($runs->map(function (FlowRun $run): array {
            $row = FlowPresenter::run($run);

            return [
                'id' => $row['id'],
                'status' => $row['status'],
                'trigger' => $row['trigger'],
                'steps' => array_map(fn (array $step) => [
                    'type' => $step['type'],
                    'status' => $step['status'],
                    'output' => $step['output'],
                    'error' => $step['error'],
                ], $row['steps']),
                'error' => $row['error'],
                'started_at' => $row['started_at'],
                'finished_at' => $row['finished_at'],
            ];
        })->all());

        return $this->ok(count($data)." of {$flow->run_count} run(s) of \"{$flow->name}\".", [
            'flow' => ListFlows::summary($flow),
            'runs' => $data,
        ]);
    }
}
