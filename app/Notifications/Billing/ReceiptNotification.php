<?php

namespace App\Notifications\Billing;

use App\Billing\Money;
use App\Models\Invoice;
use App\Notifications\Concerns\DescribesItself;
use App\Notifications\NotificationKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The receipt for a paid invoice, sent to the workspace owner.
 */
class ReceiptNotification extends Notification implements ShouldQueue
{
    use DescribesItself, Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Invoice $invoice) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationKind::Receipt, ['mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $invoice = $this->invoice;
        $total = Money::format($invoice->total_minor, $invoice->currency);
        $workspace = $invoice->team->name ?? 'your workspace';

        $mail = (new MailMessage)
            ->subject("Receipt {$invoice->number}: {$total}")
            ->greeting('Thank you, payment received')
            ->line("We received {$total} for {$workspace}.");

        foreach ($invoice->lines as $line) {
            $mail->line($line['description'].': '.Money::format((int) $line['amount_minor'], $invoice->currency));
        }

        if ($invoice->discount_minor > 0) {
            $mail->line('Discount: -'.Money::format($invoice->discount_minor, $invoice->currency));
        }

        if ($invoice->tax_minor > 0) {
            $label = (string) ($invoice->billing_snapshot['tax_label'] ?? 'Tax');
            $mail->line($label.' ('.rtrim(rtrim((string) $invoice->tax_rate, '0'), '.').'%'.($invoice->tax_inclusive ? ', included' : '').'): '.Money::format($invoice->tax_minor, $invoice->currency));
        }

        if ($invoice->period_start !== null && $invoice->period_end !== null) {
            $mail->line('Period: '.$invoice->period_start->format('j M Y').' to '.$invoice->period_end->format('j M Y').'.');
        }

        if ($invoice->team !== null) {
            $mail->action('View invoice', route('billing.invoices.show', ['team' => $invoice->team->slug, 'invoice' => $invoice->id]));
        }

        return $mail->line("Invoice number {$invoice->number}. Keep this email for your records.");
    }

    /**
     * A receipt goes out by email only; this is its shape should it ever be stored.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $invoice = $this->invoice;
        $total = Money::format($invoice->total_minor, $invoice->currency);

        return $this->payload(
            NotificationKind::Receipt,
            "Receipt {$invoice->number}: {$total}",
            'We received '.$total.' for '.($invoice->team->name ?? 'your workspace').'.',
            $invoice->team === null ? null : route('billing.invoices.show', ['team' => $invoice->team->slug, 'invoice' => $invoice->id]),
            $invoice->team_id,
            ['invoice_id' => $invoice->id],
        );
    }
}
