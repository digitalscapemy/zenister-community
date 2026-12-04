<?php

namespace App\Listeners;

use App\Enums\EmailSuppressionReason;
use App\Models\EmailSuppression;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Removes suppressed recipients before a message is sent, and cancels the send when nobody is left.
 */
class SkipSuppressedRecipients
{
    /**
     * Security-critical notifications still go to addresses suppressed for a complaint
     * (never to hard-bounced addresses).
     *
     * @var list<class-string>
     */
    public const CRITICAL_NOTIFICATIONS = [
        ResetPassword::class,
    ];

    /**
     * Returning false stops the mailer from sending the message.
     */
    public function handle(MessageSending $event): ?bool
    {
        $message = $event->message;

        $recipients = [
            'To' => $message->getTo(),
            'Cc' => $message->getCc(),
            'Bcc' => $message->getBcc(),
        ];

        $reasons = EmailSuppression::reasonsFor(array_map(
            fn (Address $address): string => $address->getAddress(),
            array_merge(...array_values($recipients)),
        ));

        if ($this->isCritical($event)) {
            $reasons = array_filter(
                $reasons,
                fn (EmailSuppressionReason $reason): bool => $reason !== EmailSuppressionReason::Complaint,
            );
        }

        if ($reasons === []) {
            return null;
        }

        $remaining = 0;

        foreach ($recipients as $header => $addresses) {
            $kept = array_values(array_filter(
                $addresses,
                fn (Address $address): bool => ! isset($reasons[EmailSuppression::normalize($address->getAddress())]),
            ));

            $remaining += count($kept);

            if (count($kept) !== count($addresses)) {
                $this->replaceRecipients($message, $header, $kept);
            }
        }

        Log::info('Mail skipped for suppressed recipients.', [
            'recipients' => array_map(fn (EmailSuppressionReason $reason): string => $reason->value, $reasons),
            'subject' => $message->getSubject(),
            'cancelled' => $remaining === 0,
        ]);

        return $remaining === 0 ? false : null;
    }

    private function isCritical(MessageSending $event): bool
    {
        $notification = $event->data['__laravel_notification'] ?? null;

        if (! is_string($notification)) {
            return false;
        }

        foreach (self::CRITICAL_NOTIFICATIONS as $critical) {
            if (is_a($notification, $critical, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<Address>  $addresses
     */
    private function replaceRecipients(Email $message, string $header, array $addresses): void
    {
        $message->getHeaders()->remove($header);

        if ($addresses !== []) {
            $message->getHeaders()->addMailboxListHeader($header, $addresses);
        }
    }
}
