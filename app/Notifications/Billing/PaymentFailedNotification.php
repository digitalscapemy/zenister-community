<?php

namespace App\Notifications\Billing;

use App\Billing\Money;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Notifications\Concerns\DescribesItself;
use App\Notifications\NotificationKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the workspace owner that a renewal could not be paid: when it will
 * be tried again, and until when the plan stays as it is.
 */
class PaymentFailedNotification extends Notification implements ShouldQueue
{
    use DescribesItself, Queueable;

    public bool $deleteWhenMissingModels = true;

    /**
     * @param  int  $attempt  0 for the first failure, then 1, 2, ... for each retry that failed too.
     */
    public function __construct(public Subscription $subscription, public ?Invoice $invoice = null, public int $attempt = 0) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationKind::PaymentFailed, ['database', 'mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $subscription = $this->subscription;
        $workspace = $subscription->team->name;
        $plan = $subscription->plan->name;
        $amount = $this->invoice === null ? null : Money::format($this->invoice->total_minor, $this->invoice->currency);

        $mail = (new MailMessage)
            ->subject($this->attempt === 0 ? "Payment failed for {$workspace}" : "Payment still failing for {$workspace}")
            ->error()
            ->line($amount === null
                ? "We could not take the payment for the {$plan} plan of {$workspace}."
                : "We could not take {$amount} for the {$plan} plan of {$workspace}.");

        $mail->line($subscription->next_dunning_at !== null
            ? 'We will try again on '.$subscription->next_dunning_at->format('j F Y').'. You can also pay now or change your payment method.'
            : 'We will not try again by ourselves. Pay now or change your payment method to keep your plan.');

        if ($subscription->grace_ends_at !== null) {
            $mail->line("Nothing changes until {$subscription->grace_ends_at->format('j F Y')}. If the payment has not gone through by then, {$workspace} moves to the free plan. Nothing is deleted.");
        }

        return $mail->action('Fix payment', $this->url());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $subscription = $this->subscription;
        $workspace = $subscription->team->name;

        return $this->payload(
            NotificationKind::PaymentFailed,
            $this->attempt === 0 ? "Payment failed for {$workspace}" : "Payment still failing for {$workspace}",
            $subscription->grace_ends_at === null
                ? "We could not take the payment for the {$subscription->plan->name} plan. Pay now or change your payment method."
                : "Nothing changes until {$subscription->grace_ends_at->format('j F Y')}. Pay now or change your payment method to keep the {$subscription->plan->name} plan.",
            $this->url(),
            $subscription->team_id,
            [
                'subscription_id' => $this->subscription->id,
                'invoice_id' => $this->invoice?->id,
                'attempt' => $this->attempt,
                'grace_ends_at' => $this->subscription->grace_ends_at?->toIso8601String(),
            ],
        );
    }

    private function url(): string
    {
        return route('billing.show', ['team' => $this->subscription->team->slug]);
    }
}
