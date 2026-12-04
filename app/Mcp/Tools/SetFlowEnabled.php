<?php

namespace App\Mcp\Tools;

use App\Actions\Flows\DisableFlow;
use App\Actions\Flows\EnableFlow;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

class SetFlowEnabled extends ZenisterTool
{
    protected string $name = 'set_flow_enabled';

    protected string $title = 'Switch a flow on or off';

    protected string $description = 'Switch a flow on (`enabled: true`) or off (`enabled: false`). A flow that is on acts by itself from then on: it can write posts, answer people and call addresses, so switch one on only when the user asked for it. Switching on is refused when the plan\'s active flows are used up (`plan_limit_reached`). Switching off lets runs that already started finish. Needs a role that may manage flows.';

    protected string $scope = Scopes::FLOWS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'flow_id' => $schema->string()->description('The flow, from list_flows.')->required(),
            'enabled' => $schema->boolean()->description('true = on, false = off.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'flow_id' => ['required', 'string'],
            'enabled' => ['required', 'boolean'],
        ]);

        $flow = ListFlows::find($context, $input['flow_id']);

        // The actions check the role.
        $flow = (bool) $input['enabled']
            ? app(EnableFlow::class)->handle($context->user, $flow)
            : app(DisableFlow::class)->handle($context->user, $flow);

        return $this->ok("\"{$flow->name}\" is now ".($flow->isActive() ? 'switched on.' : 'switched off.'), ListFlows::summary($flow));
    }
}
