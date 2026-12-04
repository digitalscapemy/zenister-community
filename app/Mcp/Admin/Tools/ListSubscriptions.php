<?php

namespace App\Mcp\Admin\Tools;

use App\Enums\SubscriptionStatus;
use App\Mcp\Admin\AdminMcpContext;
use App\Models\Subscription;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListSubscriptions extends AdminTool
{
    protected string $name = 'list_subscriptions';

    protected string $title = 'List subscriptions';

    protected string $description = 'Subscriptions, newest first: workspace, plan, status, gateway, trial and period end, whether it ends at the period end, coupon. Filter by status, workspace or plan key. Read only: subscriptions are changed in /admin or with change_workspace_plan.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(array_column(SubscriptionStatus::cases(), 'value')),
            'workspace_id' => $schema->integer(),
            'plan' => $schema->string()->description('A plan key.'),
            ...self::pageSchema($schema),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'status' => ['sometimes', 'nullable', 'string', Rule::in(array_column(SubscriptionStatus::cases(), 'value'))],
            'workspace_id' => ['sometimes', 'nullable', 'integer'],
            'plan' => ['sometimes', 'nullable', 'string', 'max:64'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Subscription::query()
            ->with(['team:id,name', 'plan:id,key,name', 'coupon:id,code'])
            ->when(filled($input['status'] ?? null), fn ($query) => $query->where('status', $input['status']))
            ->when(isset($input['workspace_id']), fn ($query) => $query->where('team_id', (int) $input['workspace_id']))
            ->when(filled($input['plan'] ?? null), fn ($query) => $query->whereHas('plan', fn ($plan) => $plan->where('key', $input['plan'])))
            ->latest('created_at');

        $page = self::page($query, $request, fn (Subscription $subscription): array => [
            'id' => $subscription->id,
            'workspace' => ['id' => $subscription->team->id, 'name' => $subscription->team->name],
            'plan' => $subscription->plan->key,
            'status' => $subscription->status->value,
            'gateway' => $subscription->gateway,
            'trial_ends_at' => self::iso($subscription->trial_ends_at),
            'current_period_end' => self::iso($subscription->current_period_end),
            'cancel_at_period_end' => (bool) $subscription->cancel_at_period_end,
            'ended_at' => self::iso($subscription->ended_at),
            'coupon' => $subscription->coupon?->code,
            'created_at' => self::iso($subscription->created_at),
        ]);

        return $this->ok(count($page['data']).' subscription(s)'.($page['has_more'] ? ', more on the next page.' : '.'), $page);
    }
}
