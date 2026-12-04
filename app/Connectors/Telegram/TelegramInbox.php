<?php

namespace App\Connectors\Telegram;

use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Inbox\InboxAction;
use App\Connectors\Inbox\InboxAuthor;
use App\Connectors\Inbox\InboxEvent;
use App\Connectors\Inbox\InboxItem;
use App\Connectors\Inbox\InboxKind;
use App\Connectors\Inbox\InboxManifest;
use App\Connectors\Inbox\InboxPage;
use App\Connectors\Inbox\InboxSent;
use App\Connectors\Inbox\InboxTarget;
use App\Connectors\Runtime\ChannelContext;
use Carbon\CarbonImmutable;

/**
 * What people write to the Zenister bot in a connected Telegram GROUP.
 *
 * The bot is shared by every workspace and sits in chats full of other
 * people's talk, so only what is addressed to it is kept:
 *
 *   - a reply to a message the bot sent (a post published from Zenister):
 *     a comment, one conversation per person per post,
 *   - a message that names the bot (@bot_username): a mention.
 *
 * Telegram delivers exactly these to a bot even in privacy mode. A reply is
 * sent as a reply to the person's message; a message can be deleted when
 * the bot is an administrator.
 *
 * Limits of the model: the Bot API has no history, so nothing can be
 * polled: items only arrive through the bot's webhook
 * (`zenister:telegram-webhook`). And for a connected broadcast CHANNEL,
 * comments live in its linked discussion group, which is a different chat
 * the bot is normally not in: those are not read.
 */
trait TelegramInbox
{
    public function inboxManifest(): InboxManifest
    {
        $actions = [InboxManifest::REPLY, InboxManifest::DELETE];

        return new InboxManifest(
            kinds: [InboxKind::Comment->value => $actions, InboxKind::Mention->value => $actions],
            webhook: true,
            polling: false,
            replyMax: [InboxKind::Comment->value => self::TEXT_MAX, InboxKind::Mention->value => self::TEXT_MAX],
        );
    }

    public function inboxPull(ChannelContext $ctx, InboxKind $kind, CarbonImmutable $since, array $cursor = []): InboxPage
    {
        // The Bot API cannot list past messages.
        return new InboxPage;
    }

    public function inboxReply(ChannelContext $ctx, InboxTarget $to, string $text): InboxSent
    {
        $chatId = (string) $ctx->channel->external_id;
        $replyTo = (int) last(explode(':', (string) ($to->messageExternalId ?? '')));

        $sent = (array) $this->call($ctx->app, 'sendMessage', array_filter([
            'chat_id' => $chatId,
            'text' => $text,
            'reply_parameters' => $replyTo > 0 ? ['message_id' => $replyTo, 'allow_sending_without_reply' => true] : null,
        ]), channel: true);

        $id = (int) ($sent['message_id'] ?? 0);

        return new InboxSent($id > 0 ? "{$chatId}:{$id}" : null);
    }

    public function inboxAct(ChannelContext $ctx, InboxTarget $item, InboxAction $action): array
    {
        $messageId = (int) last(explode(':', (string) ($item->messageExternalId ?? '')));

        if ($action !== InboxAction::Delete || $messageId <= 0) {
            throw new NotImplementedYet(self::LABEL, "the inbox action [{$action->value}]");
        }

        $this->call($ctx->app, 'deleteMessage', ['chat_id' => $ctx->channel->external_id, 'message_id' => $messageId], channel: true);

        return [];
    }

    /**
     * One Bot API update. `bot_username` is put into the payload by the
     * webhook controller: an update does not say which bot received it.
     */
    public function parseWebhook(array $payload): array
    {
        $message = $payload['message'] ?? null;
        $bot = strtolower(ltrim((string) ($payload['bot_username'] ?? ''), '@'));

        if (! is_array($message) || $bot === '') {
            return [];
        }

        $chat = (array) ($message['chat'] ?? []);
        $chatId = (string) ($chat['id'] ?? '');
        $from = (array) ($message['from'] ?? []);
        $messageId = (int) ($message['message_id'] ?? 0);
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');

        if ($chatId === '' || $messageId <= 0 || ! in_array($chat['type'] ?? null, ['group', 'supergroup'], true)
            || ! isset($from['id']) || ! empty($from['is_bot']) || ! empty($message['is_automatic_forward'])) {
            return [];
        }

        // One-time connect codes are for TelegramUpdates, not for the inbox.
        if (preg_match(TelegramUpdates::CODE_PATTERN, $text) === 1) {
            return [];
        }

        $repliedTo = is_array($message['reply_to_message'] ?? null) ? $message['reply_to_message'] : null;
        $toBot = $repliedTo !== null && strtolower((string) ($repliedTo['from']['username'] ?? '')) === $bot;
        $named = preg_match('/@'.preg_quote($bot, '/').'\b/i', $text) === 1;

        if (! $toBot && ! $named) {
            return [];
        }

        $username = is_string($from['username'] ?? null) ? $from['username'] : null;
        $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? ''));
        $postId = $toBot ? (int) ($repliedTo['message_id'] ?? 0) : 0;
        $groupName = is_string($chat['username'] ?? null) ? $chat['username'] : null;

        return [InboxEvent::item($chatId, new InboxItem(
            kind: $toBot ? InboxKind::Comment : InboxKind::Mention,
            externalId: "{$chatId}:{$messageId}",
            sentAt: InboxItem::time($message['date'] ?? null),
            body: $text,
            author: new InboxAuthor(
                id: (string) $from['id'],
                name: $name !== '' ? $name : $username,
                handle: $username !== null ? "@{$username}" : null,
                profileUrl: $username !== null ? "https://t.me/{$username}" : null,
            ),
            threadExternalId: $toBot ? "{$chatId}:{$postId}:{$from['id']}" : "{$chatId}:{$messageId}",
            postExternalId: $toBot ? "{$chatId}:{$postId}" : null,
            postUrl: $toBot && $groupName !== null ? "https://t.me/{$groupName}/{$postId}" : null,
            postExcerpt: $toBot ? mb_strimwidth((string) ($repliedTo['text'] ?? $repliedTo['caption'] ?? ''), 0, 200, '…') : null,
            url: $groupName !== null ? "https://t.me/{$groupName}/{$messageId}" : null,
        ))];
    }

    public function subscribeWebhook(ChannelContext $ctx): void
    {
        // One webhook serves the whole bot; `zenister:telegram-webhook` registers it.
    }
}
