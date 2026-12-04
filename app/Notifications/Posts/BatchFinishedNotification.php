<?php

namespace App\Notifications\Posts;

use App\Models\BatchImport;
use App\Notifications\Concerns\DescribesItself;
use App\Notifications\NotificationKind;
use App\Notifications\Recipients;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells whoever scheduled a batch that every row has been handled: how
 * many became posts, and how many stayed behind to be fixed. Sent from
 * `App\Actions\Batch\ProcessBatchRows` when a round of scheduling is over.
 *
 * In the app by default; the email is there for who asks for it.
 */
class BatchFinishedNotification extends Notification implements ShouldQueue
{
    use DescribesItself, Queueable;

    /** A batch deleted before the notification is sent needs no notification. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public BatchImport $batch) {}

    public static function announce(BatchImport $batch): void
    {
        Recipients::member($batch->team_id, $batch->scheduled_by ?? $batch->created_by)?->notify(new self($batch));
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable, NotificationKind::BatchFinished, ['database', 'mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title())
            ->line($this->body())
            ->action('Open the batch', $this->url());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->payload(
            NotificationKind::BatchFinished,
            $this->title(),
            $this->body(),
            $this->url(),
            $this->batch->team_id,
            [
                'batch_id' => $this->batch->id,
                'scheduled_rows' => $this->batch->scheduled_rows,
                'open_rows' => $this->open(),
            ],
        );
    }

    private function title(): string
    {
        $name = trim((string) $this->batch->name);

        return ($name === '' ? 'Your batch' : "Your batch \"{$name}\"").' finished scheduling';
    }

    private function body(): string
    {
        $scheduled = $this->batch->scheduled_rows;
        $open = $this->open();

        $text = $scheduled === 1 ? '1 row became a scheduled post.' : "{$scheduled} rows became scheduled posts.";

        if ($open > 0) {
            $text .= ' '.($open === 1 ? '1 row needs' : "{$open} rows need").' fixing before '.($open === 1 ? 'it' : 'they').' can be scheduled.';
        }

        return $text;
    }

    /** Rows that stayed behind: not valid, or refused when their turn came. */
    private function open(): int
    {
        return $this->batch->valid_rows + $this->batch->invalid_rows + $this->batch->failed_rows;
    }

    private function url(): string
    {
        return route('batches.edit', ['batch' => $this->batch->id, 'workspace' => $this->batch->team->slug]);
    }
}
