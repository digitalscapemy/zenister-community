<?php

namespace App\Connectors\Telegram;

use Illuminate\Support\Facades\Cache;

/**
 * Remembers where one-time connect codes were seen.
 *
 * The Zenister bot is shared by every workspace, so knowing a channel's
 * name must never be enough to post there. A person proves they control a
 * chat by posting a code in it. Updates reach us through the bot webhook,
 * or by polling when no webhook is set; either way they end up here, keyed
 * by a hash of the code, for half an hour.
 */
class TelegramUpdates
{
    public const CODE_PATTERN = '/\bZEN-[A-HJ-NP-Z2-9]{6}\b/i';

    private const TTL_SECONDS = 1800;

    /**
     * Look at one Bot API update and remember any code in it.
     *
     * @param  array<string, mixed>  $update
     */
    public function ingest(array $update): void
    {
        $post = $update['channel_post'] ?? null;
        $message = $post ?? $update['message'] ?? null;

        if (! is_array($message)) {
            return;
        }

        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        $chat = (array) ($message['chat'] ?? []);
        $type = (string) ($chat['type'] ?? '');

        if (! isset($chat['id']) || ! in_array($type, ['channel', 'group', 'supergroup'], true)) {
            return;
        }

        // A channel post is copied into the channel's discussion group. The
        // copy is not a proof for the group, and must not replace the post.
        if (! empty($message['is_automatic_forward'])) {
            return;
        }

        if (! preg_match_all(self::CODE_PATTERN, $text, $matches)) {
            return;
        }

        $sighting = [
            'chat_id' => (string) $chat['id'],
            'chat_type' => $type,
            'message_id' => (int) ($message['message_id'] ?? 0),
            // Channel posts have no sender: only administrators can post in a channel.
            'from_id' => isset($message['from']['id']) && empty($message['from']['is_bot']) ? (string) $message['from']['id'] : null,
            // Set when an anonymous group admin posts as the group itself.
            'sender_chat_id' => isset($message['sender_chat']['id']) ? (string) $message['sender_chat']['id'] : null,
        ];

        foreach (array_unique($matches[0]) as $code) {
            // The first place a code is seen is the one that counts.
            Cache::add(self::key($code), $sighting, self::TTL_SECONDS);
        }
    }

    /**
     * Where a code was seen, if it was.
     *
     * @return array{chat_id: string, chat_type: string, message_id: int, from_id: string|null, sender_chat_id: string|null}|null
     */
    public function find(string $code): ?array
    {
        $sighting = Cache::get(self::key($code));

        if (! is_array($sighting) || ! isset($sighting['chat_id'], $sighting['chat_type'])) {
            return null;
        }

        return [
            'chat_id' => (string) $sighting['chat_id'],
            'chat_type' => (string) $sighting['chat_type'],
            'message_id' => (int) ($sighting['message_id'] ?? 0),
            'from_id' => isset($sighting['from_id']) ? (string) $sighting['from_id'] : null,
            'sender_chat_id' => isset($sighting['sender_chat_id']) ? (string) $sighting['sender_chat_id'] : null,
        ];
    }

    public function forget(string $code): void
    {
        Cache::forget(self::key($code));
    }

    /**
     * The update ID to ask Telegram for next when polling.
     */
    public function offset(): ?int
    {
        $offset = Cache::get('telegram:updates:offset');

        return is_int($offset) ? $offset : null;
    }

    public function rememberOffset(int $offset): void
    {
        Cache::forever('telegram:updates:offset', $offset);
    }

    private static function key(string $code): string
    {
        return 'telegram:code:'.hash('sha256', strtoupper(trim($code)));
    }
}
