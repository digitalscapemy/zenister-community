{{-- A printable invoice. Light on purpose: it is made for paper and "Save as PDF". --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Invoice {{ $invoice->number }}</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f1f1f4; color: #16171c; font: 15px/1.5 -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; }
        .bar { display: flex; gap: 12px; justify-content: space-between; align-items: center; max-width: 820px; margin: 0 auto; padding: 20px 16px; }
        .bar a, .bar button { font: inherit; font-weight: 600; border-radius: 999px; padding: 10px 20px; border: 1px solid #d5d6dc; background: #fff; color: #16171c; text-decoration: none; cursor: pointer; }
        .bar button { background: #ff7a45; border-color: #ff7a45; color: #1b0d06; }
        .hint { max-width: 820px; margin: -8px auto 16px; padding: 0 16px; text-align: right; font-size: 13px; color: #6b6d78; }
        .sheet { max-width: 820px; margin: 0 auto 40px; background: #fff; border-radius: 20px; padding: 48px; box-shadow: 0 1px 3px rgba(0, 0, 0, .08); }
        .top { display: flex; justify-content: space-between; gap: 24px; flex-wrap: wrap; }
        h1 { margin: 0; font-size: 34px; letter-spacing: -.03em; line-height: 1.1; }
        .muted { color: #6b6d78; }
        .mono { font-variant-numeric: tabular-nums; }
        .status { display: inline-block; margin-top: 10px; padding: 4px 12px; border-radius: 999px; font-weight: 700; font-size: 13px; background: #eceef2; }
        .status.paid { background: #d9f7e8; color: #0b6b3f; }
        .status.open { background: #fff1cc; color: #7a5300; }
        .status.refunded, .status.void, .status.uncollectible { background: #fde2e2; color: #9b1c1c; }
        .parties { display: grid; grid-template-columns: 1fr 1fr; gap: 32px; margin: 40px 0 32px; }
        .parties h2 { margin: 0 0 6px; font-size: 12px; letter-spacing: .08em; text-transform: uppercase; color: #6b6d78; }
        .parties p { margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; font-size: 12px; letter-spacing: .08em; text-transform: uppercase; color: #6b6d78; padding: 10px 0; border-bottom: 2px solid #16171c; }
        td { padding: 12px 0; border-bottom: 1px solid #e6e7ec; vertical-align: top; }
        th:last-child, td:last-child { text-align: right; white-space: nowrap; }
        .totals { margin-left: auto; width: min(100%, 340px); margin-top: 16px; }
        .totals td { border: 0; padding: 6px 0; }
        .totals tr.total td { border-top: 2px solid #16171c; font-weight: 800; font-size: 18px; padding-top: 12px; }
        .foot { margin-top: 40px; font-size: 13px; }
        @media (max-width: 600px) { .sheet { padding: 24px; border-radius: 0; } .parties { grid-template-columns: 1fr; } }
        @media print {
            body { background: #fff; }
            .bar, .hint { display: none; }
            tr, .totals { break-inside: avoid; }
            .sheet { box-shadow: none; margin: 0; max-width: none; padding: 0; border-radius: 0; }
            @page { margin: 18mm; }
        }
    </style>
</head>
<body>
    <div class="bar">
        <a href="{{ $back }}">Back</a>
        <button type="button" id="invoice-print" data-test="invoice-save">Print or save as PDF</button>
    </div>
    <p class="hint">Choose "Save as PDF" as the printer in the window that opens.</p>

    <main class="sheet">
        <div class="top">
            <div>
                <h1>Invoice</h1>
                <div class="mono" data-test="invoice-number">{{ $invoice->number }}</div>
                <span class="status {{ $invoice->status->value }}">{{ $invoice->status->label() }}</span>
            </div>
            <div style="text-align: right">
                <strong>{{ $seller['name'] ?? config('app.name') }}</strong><br>
                @if (! empty($seller['registration_no']))<span class="muted">Reg. no. {{ $seller['registration_no'] }}</span><br>@endif
                @if (! empty($seller['tax_no']))<span class="muted">{{ $taxLabel }} no. {{ $seller['tax_no'] }}</span><br>@endif
                @if (! empty($seller['address']))<span class="muted">{!! nl2br(e($seller['address'])) !!}</span><br>@endif
                @if (! empty($seller['email']))<span class="muted">{{ $seller['email'] }}</span>@endif
            </div>
        </div>

        <div class="parties">
            <div>
                <h2>Billed to</h2>
                <p><strong>{{ $buyer['name'] ?? $invoice->team?->name }}</strong></p>
                @foreach (['address_line1', 'address_line2'] as $field)
                    @if (! empty($buyer[$field]))<p>{{ $buyer[$field] }}</p>@endif
                @endforeach
                @php
                    $place = trim(implode(' ', array_filter([$buyer['postcode'] ?? null, $buyer['city'] ?? null, $buyer['state'] ?? null])));
                @endphp
                @if ($place !== '')<p>{{ $place }}</p>@endif
                @if (! empty($buyer['country']))<p>{{ $buyer['country'] }}</p>@endif
                @if (! empty($buyer['email']))<p class="muted">{{ $buyer['email'] }}</p>@endif
                @if (! empty($buyer['tax_id']))<p class="muted">Tax ID {{ $buyer['tax_id'] }}</p>@endif
            </div>
            <div>
                <h2>Details</h2>
                <p>Issued <span class="mono">{{ $invoice->issued_at?->format('j F Y') }}</span></p>
                @if ($invoice->paid_at)<p>Paid <span class="mono">{{ $invoice->paid_at->format('j F Y') }}</span></p>@endif
                @if ($invoice->period_start && $invoice->period_end)
                    <p>Period <span class="mono">{{ $invoice->period_start->format('j M Y') }} to {{ $invoice->period_end->format('j M Y') }}</span></p>
                @endif
                @if ($payment)<p class="muted">Paid by {{ $payment->method ?? $payment->gateway }}</p>@endif
            </div>
        </div>

        <table>
            <thead>
                <tr><th>Description</th><th>Amount</th></tr>
            </thead>
            <tbody>
                @foreach ($invoice->lines as $line)
                    <tr>
                        <td>{{ $line['description'] ?? '' }}</td>
                        <td class="mono">{{ $money((int) ($line['amount_minor'] ?? 0)) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <table class="totals">
            <tr><td>Subtotal</td><td class="mono">{{ $money($invoice->subtotal_minor) }}</td></tr>
            @if ($invoice->discount_minor > 0)
                <tr><td>Discount</td><td class="mono">-{{ $money($invoice->discount_minor) }}</td></tr>
            @endif
            @if ($invoice->tax_minor > 0)
                <tr>
                    <td>{{ $taxLabel }} {{ $taxRate }}%@if ($invoice->tax_inclusive) (included)@endif</td>
                    <td class="mono">{{ $money($invoice->tax_minor) }}</td>
                </tr>
            @endif
            <tr class="total"><td>Total</td><td class="mono" data-test="invoice-total">{{ $money($invoice->total_minor) }}</td></tr>
            @if ($payment && $payment->refunded_minor > 0)
                <tr><td>Refunded</td><td class="mono">-{{ $money($payment->refunded_minor) }}</td></tr>
            @endif
        </table>

        <p class="foot muted">
            @if ($invoice->note){{ $invoice->note }}<br>@endif
            This invoice was generated by computer and needs no signature.
        </p>
    </main>
    {{-- The page's Content-Security-Policy only runs script that carries its nonce: no inline handlers. --}}
    <script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
        document.getElementById('invoice-print').addEventListener('click', function () { window.print(); });
        @if ($print)
            {{-- Opened from a "PDF" button: go straight to the print window. --}}
            window.addEventListener('load', function () { window.print(); });
        @endif
    </script>
</body>
</html>
