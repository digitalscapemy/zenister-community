<?php

use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Models\Invoice;
use Filament\Actions\Testing\TestAction;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingWorld;

/*
| Invoices as a PDF. No PDF library is installed, so the file comes from the
| browser: the invoice is a page made for print, and the "PDF" buttons open
| it with the print window, where "Save as PDF" gives the file.
*/

beforeEach(function () {
    $this->withoutVite();

    BillingWorld::boot();

    [$this->owner, $this->team] = BillingWorld::owner();

    $this->invoice = Invoice::query()->create([
        'team_id' => $this->team->id, 'number' => 'ZN-2026-000007', 'kind' => Invoice::KIND_SUBSCRIPTION, 'status' => InvoiceStatus::Paid,
        'currency' => 'MYR', 'subtotal_minor' => 4900, 'tax_minor' => 392, 'total_minor' => 5292, 'tax_rate' => '8.00',
        'lines' => [['description' => 'Pro plan, monthly', 'amount_minor' => 4900]], 'gateway' => 'chip', 'issued_at' => now(), 'paid_at' => now(),
        'billing_snapshot' => ['seller' => ['name' => 'Zenister Sdn Bhd'], 'buyer' => ['name' => 'Kopi Tanjung Sdn Bhd'], 'tax_label' => 'SST'],
    ]);

    $this->path = "/settings/workspaces/{$this->team->slug}/billing";
});

it('gives every invoice on the billing screen a page and a PDF link', function () {
    $url = url("{$this->path}/invoices/{$this->invoice->id}");

    $this->actingAs($this->owner)->get($this->path)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('invoices', 1)
            ->where('invoices.0.number', 'ZN-2026-000007')
            ->where('invoices.0.url', $url)
            ->where('invoices.0.pdf_url', $url.'?print=1'));
});

it('is a print page named after the invoice, which prints only when asked to', function () {
    $this->actingAs($this->owner)->get("{$this->path}/invoices/{$this->invoice->id}")
        ->assertOk()
        ->assertSee('<title>Invoice ZN-2026-000007</title>', false)
        ->assertSee('@media print', false)
        ->assertSee('Print or save as PDF')
        ->assertSee('Zenister Sdn Bhd')
        ->assertSee('Kopi Tanjung Sdn Bhd')
        ->assertSee('SST 8%')
        ->assertSee('RM 52.92')
        ->assertDontSee("window.addEventListener('load'", false);

    $this->actingAs($this->owner)->get("{$this->path}/invoices/{$this->invoice->id}?print=1")
        ->assertOk()
        ->assertSee('ZN-2026-000007')
        ->assertSee("window.addEventListener('load', function () { window.print(); });", false);
});

it('offers the same in /admin', function () {
    $admin = superadmin();

    Livewire::actingAs($admin)->test(ListInvoices::class)
        ->assertActionHasUrl(TestAction::make('open')->table($this->invoice), url("/billing/invoices/{$this->invoice->id}"))
        ->assertActionHasUrl(TestAction::make('pdf')->table($this->invoice), url("/billing/invoices/{$this->invoice->id}").'?print=1')
        ->assertActionShouldOpenUrlInNewTab(TestAction::make('pdf')->table($this->invoice));

    $this->actingAs($admin)->get("/billing/invoices/{$this->invoice->id}?print=1")
        ->assertOk()
        ->assertSee('ZN-2026-000007')
        ->assertSee('window.print();', false);

    // Not for the workspace owner, who has their own link.
    $this->actingAs($this->owner)->get("/billing/invoices/{$this->invoice->id}?print=1")->assertForbidden();
});
