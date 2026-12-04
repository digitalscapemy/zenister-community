<?php

namespace App\Mcp\Admin\Tools;

use App\Entitlements\Entitlements;
use App\Mcp\Admin\AdminLookup;
use App\Mcp\Admin\AdminMcpContext;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetWorkspace extends AdminTool
{
    protected string $name = 'get_workspace';

    protected string $title = 'Get workspace';

    protected string $description = 'One workspace: its members with their roles, its plan and subscription (status, period, coupon, gateway), per-workspace limit overrides, and how much of each plan limit it used this period (`used`, `allowed`, `remaining`; null allowed = unlimited).';

    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace_id' => $schema->integer()->description('The workspace\'s id.')->required(),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate(['workspace_id' => ['required', 'integer']]);

        $team = AdminLookup::team($input['workspace_id']);
        $team->load('subscription.plan', 'subscription.coupon')->loadCount('members');

        $summary = app(Entitlements::class)->for($team)->summary();
        $subscription = $team->subscription;

        $members = $team->members()->orderBy('users.name')->get()->map(fn (User $user): array => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->teamRole($team)?->value,
            'status' => $user->status->value,
        ])->values()->all();

        return $this->ok("{$team->name}: ".($summary['plan']['name'] ?? 'no plan').', '.count($members).' member(s).', [
            ...ListWorkspaces::brief($team),
            'timezone' => $team->timezone,
            'members' => $members,
            'subscription' => $subscription === null ? null : [
                'id' => $subscription->id,
                'plan' => ['key' => $subscription->plan->key, 'name' => $subscription->plan->name],
                'status' => $subscription->status->value,
                'gateway' => $subscription->gateway,
                'trial_ends_at' => self::iso($subscription->trial_ends_at),
                'current_period_end' => self::iso($subscription->current_period_end),
                'cancel_at_period_end' => (bool) $subscription->cancel_at_period_end,
                'coupon' => $subscription->coupon?->code,
            ],
            'limit_overrides' => $team->limit_overrides ?? [],
            'usage_period' => $summary['period'],
            'limits' => $summary['limits'],
            'features' => $summary['features'],
        ]);
    }
}
