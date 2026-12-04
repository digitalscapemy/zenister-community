<?php

namespace App\Notifications\Channels;

use App\Enums\HoldReason;
use App\Enums\PostTargetStatus;
use App\Models\Channel;
use App\Models\Post;
use App\Notifications\Concerns\DescribesItself;
use App\Notifications\NotificationKind;
use App\Notifications\Recipients;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifications;

/**
 * Tells the people who look after a workspace's channels that a platform
 * no longer accepts a channel's connection. Sent once per incident, from
 * `Channel::markReconnectRequired()`.
 */
class ChannelReconnectNotification extends Notification implements ShouldQueue
{
    use DescribesItself, Queueable;

    /** A channel deleted before the notification is sent needs no notification. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Channel $channel) {}

    /**
     * Send it to the workspace's owner and admins and to whoever connected
     * the channel. Authors whose posts were just put on hold for this
     * channel are told about that instead (PostHeldNotification), so
     * nobody hears the same thing twice.
     */
    public static function announce(Channel $channel): void
    {
        // Held already (scheduled posts), or on its way out right now and about to be held.
        $held = Post::query()
            ->where('team_id', $channel->team_id)
            ->whereNotNull('author_id')
            ->whereHas('targets', fn ($targets) => $targets
                ->where('channel_id', $channel->id)
                ->where(fn ($waiting) => $waiting
                    ->where('hold_reason', HoldReason::ChannelReconnectRequired->value)
                    ->orWhereIn('status', [
                        PostTargetStatus::Scheduled->value,
                        PostTargetStatus::Queued->value,
                        PostTargetStatus::Publishing->value,
                    ])))
            ->distinct()
            ->pluck('author_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $people = Recipients::managers($channel->team_id, [$channel->connected_by])
            ->reject(fn ($user) => in_array($user->id, $held, true));

        if ($people->isNotEmpty()) {
            Notifications::send($people, new self($channel));
        }
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationKind::ChannelReconnect, ['database', 'mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = $this->channel->name;

        return (new MailMessage)
            ->subject("{$name} needs to be reconnected")
            ->line("{$name} in {$this->channel->team->name} needs to be reconnected before Zenister can post to it.")
            ->line('Posts scheduled for this channel wait until then. Nothing is lost: they go out as soon as it is reconnected.')
            ->action('Open Channels', $this->url());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->payload(
            NotificationKind::ChannelReconnect,
            "{$this->channel->name} needs to be reconnected",
            'Posts scheduled for this channel wait until it is reconnected. Nothing is lost.',
            $this->url(),
            $this->channel->team_id,
            [
                'channel_id' => $this->channel->id,
                'channel_name' => $this->channel->name,
                'platform' => $this->channel->platform,
                'reason' => $this->channel->status_reason,
            ],
        );
    }

    private function url(): string
    {
        return route('channels', ['workspace' => $this->channel->team->slug]);
    }
}
