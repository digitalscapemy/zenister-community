<?php

namespace App\Notifications\Billing;

use App\Models\Subscription;
use App\Notifications\Concerns\DescribesItself;
use App\Notifications\NotificationKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the workspace owner that a paid plan or a trial has ended, or that
 * it will end with the period that is already paid for.
 */
class SubscriptionCancelledNotification extends Notification implements ShouldQueue
{
    use DescribesItself, Queueable;

    /** Cancelled by the owner; the plan runs until the period ends. */
    public const SCHEDULED = 'scheduled';

    /** The plan has ended as asked. */
    public const ENDED = 'ended';

    /** Ended because payment kept failing. */
    public const UNPAID = 'unpaid';

    /** The trial ran out without a subscription. */
    public const TRIAL_ENDED = 'trial_ended';

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Subscription $subscription, public string $reason = self::ENDED) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationKind::SubscriptionCancelled, ['database', 'mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $subscription = $this->subscription;
        $workspace = $subscription->team->name;
        $plan = $subscription->plan->name;
        $until = $subscription->current_period_end?->format('j F Y');

        $mail = match ($this->reason) {
            self::SCHEDULED => (new MailMessage)
                ->subject("Your {$plan} plan is cancelled")
                ->line("The {$plan} plan of {$workspace} will not renew.")
                ->line($until === null
                    ? "{$workspace} then moves to the free plan. Nothing is deleted."
                    : "You keep {$plan} until {$until}. After that {$workspace} moves to the free plan. Nothing is deleted.")
                ->line('Changed your mind? You can resume the plan any time before then.'),
            self::UNPAID => (new MailMessage)
                ->subject("Your {$plan} plan has ended")
                ->error()
                ->line("We could not take the payment for the {$plan} plan of {$workspace}, so the plan has ended.")
                ->line("{$workspace} is now on the free plan. Nothing was deleted; what goes beyond the free plan's limits is paused until you subscribe again."),
            self::TRIAL_ENDED => (new MailMessage)
                ->subject("Your {$plan} trial has ended")
                ->line("The {$plan} trial of {$workspace} has ended, and {$workspace} is now on the free plan.")
                ->line("Nothing was deleted. Subscribe to {$plan} to pick up where you left off."),
            default => (new MailMessage)
                ->subject("Your {$plan} plan has ended")
                ->line("The {$plan} plan of {$workspace} has ended, and {$workspace} is now on the free plan.")
                ->line('Nothing was deleted. You can subscribe again whenever you like.'),
        };

        return $mail->action($this->reason === self::SCHEDULED ? 'Open plan and billing' : 'See plans', $this->url());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $subscription = $this->subscription;
        $workspace = $subscription->team->name;
        $plan = $subscription->plan->name;
        $until = $subscription->current_period_end?->format('j F Y');

        [$title, $body] = match ($this->reason) {
            self::SCHEDULED => [
                "Your {$plan} plan is cancelled",
                $until === null
                    ? "{$workspace} then moves to the free plan. Nothing is deleted."
                    : "You keep {$plan} until {$until}. After that {$workspace} moves to the free plan. Nothing is deleted.",
            ],
            self::UNPAID => [
                "Your {$plan} plan has ended",
                "We could not take the payment, so {$workspace} is now on the free plan. Nothing was deleted.",
            ],
            self::TRIAL_ENDED => [
                "Your {$plan} trial has ended",
                "{$workspace} is now on the free plan. Nothing was deleted.",
            ],
            default => [
                "Your {$plan} plan has ended",
                "{$workspace} is now on the free plan. Nothing was deleted.",
            ],
        };

        return $this->payload(
            NotificationKind::SubscriptionCancelled,
            $title,
            $body,
            $this->url(),
            $subscription->team_id,
            [
                'subscription_id' => $this->subscription->id,
                'reason' => $this->reason,
                'ends_at' => $this->subscription->current_period_end?->toIso8601String(),
            ],
        );
    }

    private function url(): string
    {
        return route('billing.show', ['team' => $this->subscription->team->slug]);
    }
}
