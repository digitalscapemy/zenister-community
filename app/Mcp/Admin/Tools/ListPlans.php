<?php

namespace App\Mcp\Admin\Tools;

use App\Billing\Money;
use App\Enums\SubscriptionStatus;
use App\Mcp\Admin\AdminMcpContext;
use App\Models\Plan;
use App\Models\PlanPrice;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListPlans extends AdminTool
{
    protected string $name = 'list_plans';

    protected string $title = 'List plans';

    protected string $description = 'Every plan in display order: key, name, status (active, legacy, archived), public or not, default or not, trial days, its prices per currency and interval, its limits and features (`entitlements`), and how many workspaces are on it now.';

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $plans = Plan::query()
            ->with(['prices' => fn ($query) => $query->orderBy('currency')->orderBy('interval')])
            ->withCount(['subscriptions as workspaces_count' => fn ($query) => $query->whereNotIn(
                'status',
                array_column(SubscriptionStatus::ended(), 'value'),
            )])
            ->orderBy('sort')
            ->orderBy('name')
            ->get();

        $data = $plans->map(fn (Plan $plan): array => self::present($plan))->values()->all();

        return $this->ok(count($data).' plan(s).', ['data' => $data]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(Plan $plan): array
    {
        return [
            'id' => $plan->id,
            'key' => $plan->key,
            'name' => $plan->name,
            'description' => $plan->description,
            'status' => $plan->status->value,
            'tier' => $plan->tier,
            'is_public' => (bool) $plan->is_public,
            'is_default' => (bool) $plan->is_default,
            'trial_days' => $plan->trial_days,
            'sort' => $plan->sort,
            'workspaces' => $plan->getAttribute('workspaces_count'),
            'prices' => $plan->prices->map(fn (PlanPrice $price): array => [
                'id' => $price->id,
                'currency' => $price->currency,
                'interval' => $price->interval,
                'amount_minor' => $price->amount_minor,
                'formatted' => Money::format($price->amount_minor, $price->currency),
                'tax_inclusive' => (bool) $price->tax_inclusive,
                'status' => $price->status,
            ])->values()->all(),
            'entitlements' => $plan->entitlements,
        ];
    }
}
