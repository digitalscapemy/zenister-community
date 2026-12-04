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
 * What the "Notify people" action of a flow sends: the member's own
 * message, in the app, by email, or both.
 */
class FlowMessageNotification extends Notification implements ShouldQueue
{
    use DescribesItself, Queueable;

    /** A flow deleted before the notification is sent needs no notification. */
    public bool $deleteWhenMissingModels = true;

    /**
     * @param  list<string>  $via  `database`, `mail`
     */
    public function __construct(
        public Flow $flow,
        public string $message,
        public array $via,
        public string $trigger,
        public ?string $postId = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationKind::FlowMessage, $this->via);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->flow->name}: {$this->flow->team->name}")
            ->line($this->message)
            ->line($this->trigger)
            ->action($this->postId === null ? 'Open the flow' : 'Open the post', $this->url())
            ->line("Sent by the flow \"{$this->flow->name}\". Switch it off in Flows to stop these.");
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->payload(
            NotificationKind::FlowMessage,
            $this->message,
            "From the flow \"{$this->flow->name}\". {$this->trigger}",
            $this->inAppUrl(),
            $this->flow->team_id,
            [
                'flow_id' => $this->flow->id,
                'flow_name' => $this->flow->name,
                'message' => $this->message,
                'trigger' => $this->trigger,
                'post_id' => $this->postId,
            ],
        );
    }

    /** In the app a post opens in the composer; a flow opens its runs. */
    private function inAppUrl(): string
    {
        return $this->postId === null
            ? $this->url()
            : route('posts.edit', ['post' => $this->postId, 'workspace' => $this->flow->team->slug]);
    }

    private function url(): string
    {
        $slug = $this->flow->team->slug;

        return $this->postId === null
            ? route('flows', ['flow' => $this->flow->id, 'workspace' => $slug])
            : route('plan', ['post' => $this->postId, 'workspace' => $slug]);
    }
}
