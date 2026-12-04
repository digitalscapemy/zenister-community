<?php

namespace App\Notifications\Posts;

use App\Models\FlowRun;
use App\Models\Post;
use App\Models\PostTarget;
use App\Notifications\Concerns\DescribesItself;
use App\Notifications\NotificationKind;
use App\Posts\AfterPublishOutcomes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tells a post's author that something asked for "after it is published"
 * did not happen on a channel: the first comment, the repost, the delete
 * later. The post itself is out and stays published.
 *
 * In the app only: the post shows the failure with a "Try again", and a
 * first comment that was refused is not worth an email.
 */
class AfterPublishFailedNotification extends Notification implements ShouldQueue
{
    use DescribesItself, Queueable;

    /** A post deleted before the notification is sent needs no notification. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Post $post, public PostTarget $target, public FlowRun $run) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationKind::AfterPublishFailed, ['database']);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $action = (string) AfterPublishOutcomes::action($this->run);
        $label = AfterPublishOutcomes::label($action);
        $channel = $this->target->channel->name;

        return $this->payload(
            NotificationKind::AfterPublishFailed,
            "{$label} on {$channel} did not go through",
            $this->run->error ?? 'The post itself is out and stays published.',
            // The composer shows what failed, with "Try again".
            route('posts.edit', ['post' => $this->post->id, 'workspace' => $this->post->team->slug]),
            $this->post->team_id,
            [
                'post_id' => $this->post->id,
                'target_id' => $this->target->id,
                'channel_id' => $this->target->channel_id,
                'channel_name' => $channel,
                'platform' => $this->target->platform,
                'run_id' => $this->run->id,
                'action' => $action,
                'message' => $this->run->error ?? "{$label} on {$channel} did not go through.",
            ],
        );
    }
}
