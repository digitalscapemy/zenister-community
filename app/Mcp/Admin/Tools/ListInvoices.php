<?php

namespace App\Mcp\Admin\Tools;

use App\Billing\Money;
use App\Enums\InvoiceStatus;
use App\Mcp\Admin\AdminMcpContext;
use App\Models\Invoice;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListInvoices extends AdminTool
{
    protected string $name = 'list_invoices';

    protected string $title = 'List invoices';

    protected string $description = 'Invoices, newest first: number, workspace, status, subtotal, discount, tax and total, when issued and paid. Filter by status or workspace. Read only.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(array_column(InvoiceStatus::cases(), 'value')),
            'workspace_id' => $schema->integer(),
            ...self::pageSchema($schema),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'status' => ['sometimes', 'nullable', 'string', Rule::in(array_column(InvoiceStatus::cases(), 'value'))],
            'workspace_id' => ['sometimes', 'nullable', 'integer'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Invoice::query()
            ->with('team:id,name')
            ->when(filled($input['status'] ?? null), fn ($query) => $query->where('status', $input['status']))
            ->when(isset($input['workspace_id']), fn ($query) => $query->where('team_id', (int) $input['workspace_id']))
            ->latest('created_at');

        $page = self::page($query, $request, fn (Invoice $invoice): array => [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'workspace' => $invoice->team === null ? null : ['id' => $invoice->team->id, 'name' => $invoice->team->name],
            'kind' => $invoice->kind,
            'status' => $invoice->status->value,
            'currency' => $invoice->currency,
            'subtotal' => Money::format($invoice->subtotal_minor, $invoice->currency),
            'discount' => Money::format($invoice->discount_minor, $invoice->currency),
            'tax' => Money::format($invoice->tax_minor, $invoice->currency),
            'total' => Money::format($invoice->total_minor, $invoice->currency),
            'total_minor' => $invoice->total_minor,
            'gateway' => $invoice->gateway,
            'hosted_url' => $invoice->hosted_url,
            'issued_at' => self::iso($invoice->issued_at),
            'paid_at' => self::iso($invoice->paid_at),
        ]);

        return $this->ok(count($page['data']).' invoice(s)'.($page['has_more'] ? ', more on the next page.' : '.'), $page);
    }
}
