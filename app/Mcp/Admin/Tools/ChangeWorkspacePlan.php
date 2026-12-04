<?php

namespace App\Mcp\Admin\Tools;

use App\Actions\Billing\AssignPlan;
use App\Audit\Audit;
use App\Billing\Subscriptions;
use App\Entitlements\Entitlements;
use App\Mcp\Admin\AdminLookup;
use App\Mcp\Admin\AdminMcpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * The "Change plan" action of /admin's workspace page
 * (App\Filament\Resources\Teams\TeamActions::changePlan), step for step.
 */
#[IsDestructive]
class ChangeWorkspacePlan extends AdminTool
{
    protected string $name = 'change_workspace_plan';

    protected string $title = 'Change a workspace\'s plan';

    protected string $description = 'Move a workspace to another plan right away, without a charge, as "Change plan" in /admin does. A paid subscription it has is ended, at the payment gateway too; no money is given back by this. Ask the user first, then call with confirm: true.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace_id' => $schema->integer()->description('The workspace.')->required(),
            'plan' => $schema->string()->description('The plan\'s key ("creator") or id, from list_plans.')->required(),
            ...self::confirmSchema($schema, 'change this workspace\'s plan and end its current subscription'),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'workspace_id' => ['required', 'integer'],
            'plan' => ['required', 'string', 'max:64'],
            'confirm' => ['sometimes'],
        ]);

        $team = AdminLookup::team($input['workspace_id']);
        $plan = AdminLookup::plan($input['plan']);
        $current = app(Entitlements::class)->for($team)->subscription()?->plan;

        if ($current?->id === $plan->id) {
            return $this->ok("{$team->name} is already on {$plan->name}.", ['workspace_id' => $team->id, 'plan' => $plan->key, 'changed' => false]);
        }

        self::requireConfirm($request, "move {$team->name} from ".($current->name ?? 'no plan')." to {$plan->name}");

        // A plan the workspace pays for must stop being charged first.
        app(Subscriptions::class)->asAdmin(fn (Subscriptions $subscriptions) => $subscriptions->stopCharging($team));

        DB::transaction(function () use ($team, $plan, $current, $context): void {
            app(AssignPlan::class)->handle($team, $plan);

            Audit::admin('admin.workspace.plan_changed', $team, [
                'from' => $current?->key,
                'to' => $plan->key,
            ], team: $team, summary: "{$team->name}: ".($current->name ?? 'no plan')." to {$plan->name}", by: $context->user);
        });

        app(Entitlements::class)->forget($team);

        return $this->ok("{$team->name} moved to {$plan->name}.", [
            'workspace_id' => $team->id,
            'from' => $current?->key,
            'plan' => $plan->key,
            'changed' => true,
        ]);
    }
}
