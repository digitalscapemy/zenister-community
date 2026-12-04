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
 * Sent once, a few days before a trial ends.
 */
class TrialEndingNotification extends Notification implements ShouldQueue
{
    use DescribesItself, Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Subscription $subscription) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationKind::TrialEnding, ['database', 'mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $subscription = $this->subscription;
        $workspace = $subscription->team->name;
        $plan = $subscription->plan->name;
        $ends = $subscription->trial_ends_at?->format('j F Y') ?? 'soon';

        return (new MailMessage)
            ->subject("Your {$plan} trial ends on {$ends}")
            ->line("The {$plan} trial of {$workspace} ends on {$ends}.")
            ->line("Subscribe before then to keep everything {$plan} gives you. If you do nothing, {$workspace} moves to the free plan on that day. Nothing is deleted.")
            ->action("Keep {$plan}", $this->url());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $subscription = $this->subscription;
        $workspace = $subscription->team->name;
        $plan = $subscription->plan->name;
        $ends = $subscription->trial_ends_at?->format('j F Y') ?? 'soon';

        return $this->payload(
            NotificationKind::TrialEnding,
            "Your {$plan} trial ends on {$ends}",
            "Subscribe before then to keep {$plan} for {$workspace}. If you do nothing, it moves to the free plan. Nothing is deleted.",
            $this->url(),
            $subscription->team_id,
            [
                'subscription_id' => $this->subscription->id,
                'trial_ends_at' => $this->subscription->trial_ends_at?->toIso8601String(),
            ],
        );
    }

    private function url(): string
    {
        return route('billing.show', ['team' => $this->subscription->team->slug]);
    }
}
