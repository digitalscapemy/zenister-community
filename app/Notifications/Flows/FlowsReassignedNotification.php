<?php

namespace App\Notifications\Flows;

use App\Models\Flow;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Concerns\DescribesItself;
use App\Notifications\NotificationKind;
use App\Notifications\Recipients;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * Tells a workspace's owner that flows now act as them, because the
 * member they acted as left the workspace or may no longer manage flows.
 * One notice per hand-over, however many flows it moved. Sent from
 * `App\Actions\Flows\ReassignFlowActors`.
 */
class FlowsReassignedNotification extends Notification implements ShouldQueue
{
    use DescribesItself, Queueable;

    public bool $deleteWhenMissingModels = true;

    /**
     * @param  list<string>  $flowNames
     */
    public function __construct(public Team $team, public array $flowNames, public ?string $fromName = null) {}

    /**
     * Tell the new member, once the hand-over is really written.
     *
     * @param  Collection<int, Flow>  $flows  The flows that were handed over.
     */
    public static function announce(Team $team, Collection $flows, ?int $from, int $to): void
    {
        $flowNames = array_values($flows->map(fn (Flow $flow) => $flow->name)->all());

        if ($flowNames === []) {
            return;
        }

        $fromName = $from === null ? null : User::query()->whereKey($from)->value('name');

        DB::afterCommit(fn () => rescue(fn () => Recipients::member($team->id, $to)?->notify(new self($team, $flowNames, $fromName))));
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationKind::FlowReassigned, ['database', 'mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->title())
            ->line($this->body())
            ->line('Nothing stopped: the flows keep running. What they post, reply or send is now done in your name, with what your role allows.');

        foreach (array_slice($this->flowNames, 0, 10) as $name) {
            $mail->line("\"{$name}\"");
        }

        return $mail->action('Open Flows', $this->url());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->payload(
            NotificationKind::FlowReassigned,
            $this->title(),
            $this->body(),
            $this->url(),
            $this->team->id,
            ['flow_names' => array_slice($this->flowNames, 0, 20), 'flows' => count($this->flowNames), 'from' => $this->fromName],
        );
    }

    private function title(): string
    {
        $count = count($this->flowNames);

        return $count === 1
            ? "The flow \"{$this->flowNames[0]}\" now acts as you"
            : "{$count} flows now act as you";
    }

    private function body(): string
    {
        $who = $this->fromName ?? 'The member they acted as';

        return "{$who} left {$this->team->name} or can no longer manage flows, so ".(count($this->flowNames) === 1 ? 'it was' : 'they were').' handed to you.';
    }

    private function url(): string
    {
        return route('flows', ['workspace' => $this->team->slug]);
    }
}
