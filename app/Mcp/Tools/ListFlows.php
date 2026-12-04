<?php

namespace App\Mcp\Tools;

use App\Enums\TeamPermission;
use App\Flows\FlowPresenter;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ToolError;
use App\Models\Flow;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListFlows extends ZenisterTool
{
    protected string $name = 'list_flows';

    protected string $title = 'List flows';

    protected string $description = 'The workspace\'s flows (automations: "when this happens, do that") with what sets each off, what it does, whether it is switched on (`status`: active, paused, or errored when Zenister switched it off after failures; `paused_reason` says why) and how its last run went. Flows are built in Zenister (Flows); from here they can be read and switched on or off.';

    protected string $scope = Scopes::FLOWS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $context->requirePermission(TeamPermission::ViewFlows, 'see flows');

        $flows = Flow::query()->where('team_id', $context->team->id)->orderBy('name')->orderBy('id')->limit(200)->get();

        $data = array_values($flows->map(fn (Flow $flow) => self::summary($flow))->all());

        return $this->ok(count($data).' flow(s).', ['data' => $data]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function summary(Flow $flow): array
    {
        $row = FlowPresenter::flow($flow);

        return [
            'id' => $flow->id,
            'name' => $flow->name,
            'status' => $flow->status->value,
            'trigger' => $row['trigger'],
            'conditions' => $row['conditions'],
            'actions' => $row['actions'],
            'run_count' => $flow->run_count,
            'last_run_at' => $row['last_run_at'],
            'last_run_status' => $row['last_run_status'],
            'paused_reason' => $flow->paused_reason,
        ];
    }

    /**
     * The flow an agent named, looked up inside the token's workspace.
     */
    public static function find(McpContext $context, mixed $id): Flow
    {
        $flow = is_string($id) && Str::isUuid($id)
            ? Flow::query()->where('team_id', $context->team->id)->find(strtolower($id))
            : null;

        return $flow?->setRelation('team', $context->team)
            ?? throw new ToolError('not_found', 'No flow with that flow_id exists in this workspace.', 404);
    }
}
