<?php

namespace App\Notifications\Billing;

use App\Entitlements\Limit;
use App\Models\Team;
use App\Notifications\Concerns\DescribesItself;
use App\Notifications\NotificationKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a workspace's owner and admins that 80% of a monthly limit is
 * used. Said once per limit and month (`usage_counters.notified_80_at`);
 * see `App\Notifications\UsageNotices`.
 */
class UsageNearLimitNotification extends Notification implements ShouldQueue
{
    use DescribesItself, Queueable;

    public bool $deleteWhenMissingModels = true;

    /**
     * @param  string  $resetsOn  The day the count starts again, `Y-m-d`.
     */
    public function __construct(public Team $team, public Limit $limit, public int $used, public int $allowed, public string $resetsOn) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationKind::UsageNearLimit, ['database', 'mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title())
            ->line($this->body())
            ->line('When the limit is reached, anything more is turned away until then. Nothing that is already scheduled is touched.')
            ->action('Open plan and billing', $this->url());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->payload(
            NotificationKind::UsageNearLimit,
            $this->title(),
            $this->body(),
            $this->url(),
            $this->team->id,
            [
                'limit' => $this->limit->apiName(),
                'used' => $this->used,
                'allowed' => $this->allowed,
                'resets_on' => $this->resetsOn,
            ],
        );
    }

    private function title(): string
    {
        return "{$this->team->name} has used {$this->percent()}% of its {$this->limit->label()}";
    }

    private function body(): string
    {
        $date = date_create_immutable($this->resetsOn);
        $resets = $date === false ? $this->resetsOn : $date->format('j F Y');

        return number_format($this->used).' of '.number_format($this->allowed)." {$this->limit->label()} are used. The count starts again on {$resets}.";
    }

    private function percent(): int
    {
        return $this->allowed <= 0 ? 100 : min(100, (int) floor($this->used * 100 / $this->allowed));
    }

    private function url(): string
    {
        return route('billing.show', ['team' => $this->team->slug]);
    }
}
