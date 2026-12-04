<?php

namespace App\Mcp\Admin\Tools;

use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Enums\PlanStatus;
use App\Filament\Resources\Plans\PlanResource;
use App\Mcp\Admin\AdminLookup;
use App\Mcp\Admin\AdminMcpContext;
use App\Mcp\Support\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

/**
 * The plan fields /admin's plan form edits that are safe to change by
 * conversation. The key never changes; limits, features, prices and the
 * default flag stay in /admin, where their effects are shown.
 */
class UpdatePlan extends AdminTool
{
    private const FIELDS = ['name', 'description', 'status', 'trial_days', 'is_public', 'sort'];

    protected string $name = 'update_plan';

    protected string $title = 'Update plan';

    protected string $description = 'Change a plan\'s name, description, status, trial days, whether it is public (on the pricing page) or its display order. Only the fields sent change. A legacy or archived plan stays on the workspaces that have it but cannot be chosen any more. Prices, limits, features and the default plan are changed in /admin only.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'plan' => $schema->string()->description('The plan\'s key or id.')->required(),
            'name' => $schema->string()->description('Up to 255 characters.'),
            'description' => $schema->string()->description('Up to 1000 characters. Empty string removes it.'),
            'status' => $schema->string()->enum(array_column(PlanStatus::cases(), 'value')),
            'trial_days' => $schema->integer()->description('0 to 365.'),
            'is_public' => $schema->boolean()->description('Shown on the pricing page and in the plan picker.'),
            'sort' => $schema->integer()->description('Display order, lower first.'),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'plan' => ['required', 'string', 'max:64'],
            'name' => ['sometimes', 'string', 'min:1', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status' => ['sometimes', 'string', Rule::in(array_column(PlanStatus::cases(), 'value'))],
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'is_public' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer'],
        ]);

        $plan = AdminLookup::plan($input['plan']);
        $changes = Arr::only($input, self::FIELDS);

        if ($changes === []) {
            throw new ToolError('validation_failed', 'Send at least one of: '.implode(', ', self::FIELDS).'.', 422);
        }

        if (array_key_exists('description', $changes) && $changes['description'] === '') {
            $changes['description'] = null;
        }

        if ($plan->is_default && isset($changes['status']) && $changes['status'] !== PlanStatus::Active->value) {
            throw new ToolError('refused', 'The default plan must stay active. Make another plan the default in /admin first.', 422);
        }

        $before = PlanResource::auditSnapshot($plan);
        $plan->update($changes);
        $diff = Audit::diff($before, PlanResource::auditSnapshot($plan));

        if ($diff !== []) {
            Audit::admin('admin.plan.updated', $plan, $diff, summary: $plan->name, by: $context->user);
            app(Entitlements::class)->flush();
        }

        return $this->ok($diff === [] ? 'Nothing changed.' : "{$plan->name} updated.", [
            'plan' => ListPlans::present($plan->fresh(['prices']) ?? $plan),
            'fields_changed' => $diff['fields_changed'] ?? [],
        ]);
    }
}
