<?php

namespace App\Notifications\Posts;

use App\Models\Post;
use App\Models\PostTarget;
use App\Notifications\Concerns\DescribesItself;
use App\Notifications\NotificationKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a post's author that a channel needs a reconnect and their posts
 * for it are waiting. Sent once per channel and incident, not per post.
 */
class PostHeldNotification extends Notification implements ShouldQueue
{
    use DescribesItself, Queueable;

    /** A post deleted before the notification is sent needs no notification. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Post $post, public PostTarget $target) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationKind::PostHeld, ['database', 'mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $channel = $this->target->channel->name;

        return (new MailMessage)
            ->subject("{$channel} needs to be reconnected")
            ->line("{$channel} needs to be reconnected before we can post to it.")
            ->line('Your scheduled posts for this channel are waiting. Nothing is lost: they go out as soon as the channel is reconnected.')
            ->action('Open Channels', $this->url());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $channel = $this->target->channel->name;

        return $this->payload(
            NotificationKind::PostHeld,
            "{$channel} needs to be reconnected",
            'Your scheduled posts for this channel are waiting. They go out as soon as it is reconnected.',
            $this->url(),
            $this->post->team_id,
            [
                'post_id' => $this->post->id,
                'target_id' => $this->target->id,
                'channel_id' => $this->target->channel_id,
                'channel_name' => $this->target->channel->name,
                'platform' => $this->target->platform,
                'hold_reason' => $this->target->hold_reason?->value,
                'message' => "{$channel} needs to be reconnected before we can post to it.",
            ],
        );
    }

    private function url(): string
    {
        return route('channels', ['workspace' => $this->post->team->slug]);
    }
}
