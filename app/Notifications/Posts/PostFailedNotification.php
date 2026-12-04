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
use Illuminate\Support\Str;

/**
 * Tells a post's author that a channel failed for good. Sent once per
 * incident, never for a retry that is still running.
 */
class PostFailedNotification extends Notification implements ShouldQueue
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
        return $this->channelsFor($notifiable, NotificationKind::PostFailed, ['database', 'mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $channel = $this->target->channel->name;

        return (new MailMessage)
            ->subject("Your post to {$channel} did not go out")
            ->line($this->target->error_message ?? "We could not publish your post to {$channel}.")
            ->line('"'.Str::limit((string) ($this->target->body_override ?? $this->post->body), 140).'"')
            ->action('Open the post', $this->url())
            ->line('Nothing else is tried by itself. Open the post to fix it or try again.');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $channel = $this->target->channel->name;

        return $this->payload(
            NotificationKind::PostFailed,
            "Your post to {$channel} did not go out",
            $this->target->error_message ?? "We could not publish your post to {$channel}.",
            // In the app the post opens in the composer, where it is fixed and tried again.
            route('posts.edit', ['post' => $this->post->id, 'workspace' => $this->post->team->slug]),
            $this->post->team_id,
            [
                'post_id' => $this->post->id,
                'target_id' => $this->target->id,
                'channel_id' => $this->target->channel_id,
                'channel_name' => $this->target->channel->name,
                'platform' => $this->target->platform,
                'error_class' => $this->target->error_class?->value,
                'error_code' => $this->target->error_code,
                'message' => $this->target->error_message,
            ],
        );
    }

    private function url(): string
    {
        return route('plan', ['post' => $this->post->id, 'workspace' => $this->post->team->slug]);
    }
}
