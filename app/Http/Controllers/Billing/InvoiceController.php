<?php

namespace App\Http\Controllers\Billing;

use App\Billing\Money;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Team;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * An invoice as a plain page made for printing: "Save as PDF" in the
 * browser's print dialog gives the file. No PDF is generated on the server
 * (no PDF library is installed). With `?print=1` the page opens the print
 * window by itself; the browser names the file after the page title,
 * "Invoice ZN-2026-000123".
 */
class InvoiceController extends Controller
{
    /**
     * An invoice of a workspace, for its owner and admins.
     */
    public function show(Request $request, Team $team): View
    {
        Gate::authorize('workspace', [TeamPermission::ViewBilling, $team]);

        $id = $request->route('invoice');

        abort_unless(is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        $invoice = Invoice::query()->where('team_id', $team->id)->whereNotNull('number')->findOrFail($id);

        return $this->page($request, $invoice, route('billing.show', ['team' => $team->slug]));
    }

    /**
     * Any invoice, for a superadmin (linked from /admin).
     */
    public function admin(Request $request, string $invoice): View
    {
        abort_unless((bool) $request->user()?->canAccessAdmin(), 403);
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $invoice) === 1, 404);

        return $this->page($request, Invoice::query()->whereNotNull('number')->findOrFail($invoice), url('/admin/invoices'));
    }

    private function page(Request $request, Invoice $invoice, string $back): View
    {
        $snapshot = $invoice->billing_snapshot ?? [];
        $money = fn (int $minor): string => Money::format($minor, $invoice->currency);

        return view('billing.invoice', [
            'invoice' => $invoice,
            'seller' => (array) ($snapshot['seller'] ?? []),
            'buyer' => (array) ($snapshot['buyer'] ?? []),
            'taxLabel' => (string) ($snapshot['tax_label'] ?? 'Tax'),
            'taxRate' => rtrim(rtrim((string) $invoice->tax_rate, '0'), '.'),
            'money' => $money,
            'payment' => $invoice->payments()->whereIn('status', ['succeeded', 'refunded', 'partially_refunded'])->latest('paid_at')->first(),
            'back' => $back,
            // `?print=1` (the "PDF" buttons) opens the print window as the page loads.
            'print' => $request->boolean('print'),
        ]);
    }
}
