<?php

namespace App\Notifications\Flows;

use App\Models\Flow;
use App\Notifications\Concerns\DescribesItself;
use App\Notifications\NotificationKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a flow's owner that Zenister paused it because its runs kept
 * failing. Sent once, when the flow is paused.
 */
class FlowPausedNotification extends Notification implements ShouldQueue
{
    use DescribesItself, Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Flow $flow) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationKind::FlowPaused, ['database', 'mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Your flow \"{$this->flow->name}\" was paused")
            ->line("The flow \"{$this->flow->name}\" in {$this->flow->team->name} failed {$this->flow->consecutive_failures} times in a row, so Zenister paused it.")
            ->line($this->flow->paused_reason ?? 'Open its run history to see what went wrong.')
            ->action('Open the flow', $this->url())
            ->line('Nothing runs until you switch it back on.');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->payload(
            NotificationKind::FlowPaused,
            "The flow \"{$this->flow->name}\" was switched off",
            $this->flow->paused_reason ?? "It failed {$this->flow->consecutive_failures} times in a row. Nothing runs until you switch it back on.",
            $this->url(),
            $this->flow->team_id,
            [
                'flow_id' => $this->flow->id,
                'flow_name' => $this->flow->name,
                'failures' => $this->flow->consecutive_failures,
                'message' => $this->flow->paused_reason,
            ],
        );
    }

    private function url(): string
    {
        return route('flows', ['flow' => $this->flow->id, 'workspace' => $this->flow->team->slug]);
    }
}
