<?php

namespace App\Connectors\OAuth;

use App\Connectors\Inbox\InboxAuthor;
use App\Connectors\Inbox\InboxEvent;
use App\Connectors\Inbox\InboxItem;
use App\Connectors\Inbox\InboxKind;
use App\Connectors\Runtime\AppCredentials;
use Illuminate\Http\Request;

/**
 * What Meta's webhooks (Facebook Pages, Instagram) have in common: the
 * subscription handshake, the signature, and the shape of a messaging
 * event.
 *
 * Handshake: Meta calls the address with `hub.mode=subscribe`, the verify
 * token typed in the developer console and a challenge to echo.
 * Signature: `X-Hub-Signature-256` is `sha256=` plus the HMAC of the raw
 * body with the app secret.
 */
final class MetaWebhooks
{
    /**
     * The challenge to answer a subscription handshake with, or null when
     * the request is not a valid one. Without a saved verify token every
     * handshake is refused.
     */
    public static function challenge(Request $request, AppCredentials $app): ?string
    {
        $expected = $app->get('webhook_verify_token');
        $given = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        if ($expected === null || ! is_string($given) || ! is_string($challenge) || $request->query('hub_mode') !== 'subscribe') {
            return null;
        }

        return hash_equals($expected, $given) ? $challenge : null;
    }

    /**
     * Whether the body was signed with the app's secret.
     */
    public static function signed(Request $request, AppCredentials $app): bool
    {
        $secret = $app->get('app_secret');
        $header = $request->header('X-Hub-Signature-256');

        if ($secret === null || ! is_string($header) || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $request->getContent(), $secret), substr($header, 7));
    }

    /**
     * The messages of one entry's `messaging` list (Messenger and Instagram
     * Direct share the shape). The conversation is named after the other
     * person's ID, which is also what a reply is addressed to.
     *
     * @param  array<string, mixed>  $entry
     * @return list<InboxEvent>
     */
    public static function messages(array $entry, string $accountId): array
    {
        $events = [];

        foreach ((array) ($entry['messaging'] ?? []) as $event) {
            $message = is_array($event) ? ($event['message'] ?? null) : null;
            $sender = (string) ($event['sender']['id'] ?? '');
            $recipient = (string) ($event['recipient']['id'] ?? '');
            $id = is_array($message) ? (string) ($message['mid'] ?? '') : '';

            if (! is_array($message) || $id === '' || $sender === '' || $recipient === '') {
                continue;
            }

            if (! empty($message['is_deleted'])) {
                $events[] = InboxEvent::item($accountId, InboxItem::removed(InboxKind::DirectMessage, $id));

                continue;
            }

            $fromSelf = ! empty($message['is_echo']) || $sender === $accountId;
            $other = $fromSelf ? $recipient : $sender;
            $attachments = [];

            foreach ((array) ($message['attachments'] ?? []) as $attachment) {
                $url = $attachment['payload']['url'] ?? null;

                if (is_string($url) && $url !== '') {
                    $attachments[] = ['type' => (string) ($attachment['type'] ?? 'file'), 'url' => $url];
                }
            }

            $events[] = InboxEvent::item($accountId, new InboxItem(
                kind: InboxKind::DirectMessage,
                externalId: $id,
                sentAt: InboxItem::time($event['timestamp'] ?? null),
                body: (string) ($message['text'] ?? ''),
                author: $fromSelf ? null : new InboxAuthor(id: $sender),
                fromSelf: $fromSelf,
                threadExternalId: $other,
                participant: new InboxAuthor(id: $other),
                attachments: $attachments,
            ));
        }

        return $events;
    }
}
