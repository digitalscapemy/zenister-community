<?php

namespace App\Mcp\Admin\Tools;

use App\Billing\Money;
use App\Enums\PaymentStatus;
use App\Mcp\Admin\AdminMcpContext;
use App\Models\Payment;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListPayments extends AdminTool
{
    protected string $name = 'list_payments';

    protected string $title = 'List payments';

    protected string $description = 'Payments, newest first: workspace, amount, refunded, status, gateway, method, why it failed. Filter by status or workspace. Read only: refunds are made in /admin.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(array_column(PaymentStatus::cases(), 'value')),
            'workspace_id' => $schema->integer(),
            ...self::pageSchema($schema),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'status' => ['sometimes', 'nullable', 'string', Rule::in(array_column(PaymentStatus::cases(), 'value'))],
            'workspace_id' => ['sometimes', 'nullable', 'integer'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Payment::query()
            ->with(['team:id,name', 'invoice:id,number'])
            ->when(filled($input['status'] ?? null), fn ($query) => $query->where('status', $input['status']))
            ->when(isset($input['workspace_id']), fn ($query) => $query->where('team_id', (int) $input['workspace_id']))
            ->latest('created_at');

        $page = self::page($query, $request, fn (Payment $payment): array => [
            'id' => $payment->id,
            'workspace' => $payment->team === null ? null : ['id' => $payment->team->id, 'name' => $payment->team->name],
            'invoice' => $payment->invoice?->number,
            'amount' => Money::format($payment->amount_minor, $payment->currency),
            'amount_minor' => $payment->amount_minor,
            'refunded_minor' => $payment->refunded_minor,
            'currency' => $payment->currency,
            'status' => $payment->status->value,
            'gateway' => $payment->gateway,
            'method' => $payment->method,
            'failure' => $payment->failure_message,
            'paid_at' => self::iso($payment->paid_at),
            'created_at' => self::iso($payment->created_at),
        ]);

        return $this->ok(count($page['data']).' payment(s)'.($page['has_more'] ? ', more on the next page.' : '.'), $page);
    }
}
