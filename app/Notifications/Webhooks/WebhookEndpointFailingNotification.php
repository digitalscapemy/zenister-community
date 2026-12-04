<?php

namespace App\Notifications\Webhooks;

use App\Models\WebhookEndpoint;
use App\Notifications\Concerns\DescribesItself;
use App\Notifications\NotificationKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a workspace's owners and admins about a webhook endpoint that keeps
 * failing: a warning after two days, and again when Zenister switches it
 * off (docs/API.md section 5.5).
 */
class WebhookEndpointFailingNotification extends Notification implements ShouldQueue
{
    use DescribesItself, Queueable;

    /** An endpoint deleted before the notification is sent needs no notification. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public WebhookEndpoint $endpoint, public bool $disabled) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, $this->kind(), ['database', 'mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = $this->endpoint->displayUrl();

        if (! $this->disabled) {
            return (new MailMessage)
                ->subject('A webhook endpoint keeps failing')
                ->line("Zenister has not been able to deliver events to {$url} for two days.")
                ->line('We keep trying. If nothing gets through for five days, the endpoint is switched off.')
                ->action('Open webhooks', $this->url());
        }

        return (new MailMessage)
            ->subject('A webhook endpoint was switched off')
            ->line($this->endpoint->disabled_reason === WebhookEndpoint::DISABLED_GONE
                ? "{$url} answered that it is gone for good (410), so Zenister stopped sending events to it."
                : "Zenister could not deliver events to {$url} for five days, so it stopped sending events to it.")
            ->line('Events that happen while it is off are not sent later. Switch it back on once the address works again.')
            ->action('Open webhooks', $this->url());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $url = $this->endpoint->displayUrl();

        return $this->payload(
            $this->kind(),
            $this->disabled ? 'A webhook endpoint was switched off' : 'A webhook endpoint keeps failing',
            $this->disabled
                ? "Zenister stopped sending events to {$url}. Switch it back on once the address works again."
                : "Events have not reached {$url} for two days. After five days it is switched off.",
            $this->url(),
            $this->endpoint->team_id,
            [
                'webhook_id' => $this->endpoint->id,
                'endpoint_url' => $url,
                'reason' => $this->endpoint->disabled_reason,
            ],
        );
    }

    private function kind(): NotificationKind
    {
        return $this->disabled ? NotificationKind::WebhookDisabled : NotificationKind::WebhookFailing;
    }

    private function url(): string
    {
        return route('webhooks.index', ['team' => $this->endpoint->team->slug]);
    }
}
