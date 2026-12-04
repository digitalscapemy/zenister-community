<?php

namespace App\Connectors\Instagram;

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
use App\Connectors\OAuth\MetaGraph;
use App\Connectors\OAuth\MetaWebhooks;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\PlatformHttp;
use Carbon\CarbonImmutable;

/**
 * The inbox of an Instagram professional account (Instagram Login):
 * comments on its media and direct messages.
 *
 * Comments are read from the 25 newest media in one call, replies
 * included. Instagram has no "like a comment" call; a comment can be
 * answered, hidden and deleted.
 *
 * Direct messages: a conversation is named after the other person's
 * Instagram-scoped ID. Meta only accepts a reply within 24 hours of the
 * person's last message.
 *
 * Webhooks: the Instagram object's `comments` and `messages` fields; the
 * account is subscribed to the app once (`subscribeWebhook`). Mentions are
 * not read: their webhook only names IDs and reading them needs a call per
 * mention.
 */
trait InstagramInbox
{
    public function inboxManifest(): InboxManifest
    {
        return new InboxManifest(
            kinds: [
                InboxKind::Comment->value => [InboxManifest::REPLY, InboxManifest::HIDE, InboxManifest::DELETE],
                InboxKind::DirectMessage->value => [InboxManifest::REPLY],
            ],
            webhook: true,
            scopes: [
                InboxKind::Comment->value => ['instagram_business_manage_comments'],
                InboxKind::DirectMessage->value => ['instagram_business_manage_messages'],
            ],
            replyWindows: [InboxKind::DirectMessage->value => 86400],
            replyMax: [InboxKind::Comment->value => 2200, InboxKind::DirectMessage->value => 1000],
        );
    }

    public function inboxPull(ChannelContext $ctx, InboxKind $kind, CarbonImmutable $since, array $cursor = []): InboxPage
    {
        return match ($kind) {
            InboxKind::Comment => new InboxPage($this->inboxComments($ctx, $since)),
            InboxKind::DirectMessage => new InboxPage($this->inboxConversations($ctx, $since)),
            default => new InboxPage,
        };
    }

    public function inboxReply(ChannelContext $ctx, InboxTarget $to, string $text): InboxSent
    {
        if ($to->kind === InboxKind::DirectMessage) {
            $sent = MetaGraph::post(self::LABEL, $this->url($ctx, 'me/messages'), $this->accessToken($ctx), [
                'recipient' => ['id' => $to->participantId ?? $to->threadExternalId],
                'message' => ['text' => $text],
            ]);

            return new InboxSent(is_string($sent['message_id'] ?? null) ? $sent['message_id'] : null);
        }

        $sent = MetaGraph::post(self::LABEL, $this->url($ctx, "{$to->threadExternalId}/replies"), $this->accessToken($ctx), ['message' => $text]);

        return new InboxSent(is_string($sent['id'] ?? null) ? $sent['id'] : null);
    }

    public function inboxAct(ChannelContext $ctx, InboxTarget $item, InboxAction $action): array
    {
        $id = $item->messageExternalId;

        if ($item->kind !== InboxKind::Comment || $id === null || in_array($action, [InboxAction::Like, InboxAction::Unlike], true)) {
            throw new NotImplementedYet(self::LABEL, "the inbox action [{$action->value}] here");
        }

        if ($action === InboxAction::Delete) {
            MetaGraph::delete(self::LABEL, $this->url($ctx, $id), $this->accessToken($ctx));

            return [];
        }

        MetaGraph::post(self::LABEL, $this->url($ctx, $id), $this->accessToken($ctx), ['hide' => $action === InboxAction::Hide ? 'true' : 'false']);

        return [];
    }

    public function parseWebhook(array $payload): array
    {
        if (($payload['object'] ?? null) !== 'instagram') {
            return [];
        }

        $events = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            $accountId = is_array($entry) ? (string) ($entry['id'] ?? '') : '';

            if (! is_array($entry) || $accountId === '') {
                continue;
            }

            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = is_array($change) ? ($change['value'] ?? null) : null;
                $id = is_array($value) ? (string) ($value['id'] ?? '') : '';

                if (! is_array($value) || ($change['field'] ?? null) !== 'comments' || $id === '') {
                    continue;
                }

                $fromId = (string) ($value['from']['id'] ?? '');
                $username = is_string($value['from']['username'] ?? null) ? $value['from']['username'] : null;
                $parentId = (string) ($value['parent_id'] ?? '');
                $mediaId = (string) ($value['media']['id'] ?? '');

                $events[] = InboxEvent::item($accountId, new InboxItem(
                    kind: InboxKind::Comment,
                    externalId: $id,
                    // The change itself carries no time; the entry does.
                    sentAt: InboxItem::time($entry['time'] ?? null),
                    body: (string) ($value['text'] ?? ''),
                    author: self::inboxAuthor($fromId, $username),
                    fromSelf: $fromId === $accountId,
                    threadExternalId: $parentId !== '' ? $parentId : $id,
                    parentExternalId: $parentId !== '' ? $parentId : null,
                    postExternalId: $mediaId !== '' ? $mediaId : null,
                ));
            }

            array_push($events, ...MetaWebhooks::messages($entry, $accountId));
        }

        return $events;
    }

    public function subscribeWebhook(ChannelContext $ctx): void
    {
        MetaGraph::post(self::LABEL, $this->url($ctx, 'me/subscribed_apps'), $this->accessToken($ctx), ['subscribed_fields' => 'comments,messages']);
    }

    private static function inboxAuthor(string $id, ?string $username): InboxAuthor
    {
        return new InboxAuthor(
            id: $id !== '' ? $id : null,
            name: $username,
            handle: $username !== null && $username !== '' ? "@{$username}" : null,
            profileUrl: $username !== null && $username !== '' ? "https://www.instagram.com/{$username}/" : null,
        );
    }

    /**
     * @return list<InboxItem>
     */
    private function inboxComments(ChannelContext $ctx, CarbonImmutable $since): array
    {
        $accountId = (string) $ctx->channel->external_id;
        $ownHandle = ltrim((string) $ctx->channel->handle, '@');
        $comment = 'id,text,timestamp,username,from{id,username},hidden,parent_id';

        $media = $this->graphGet($ctx, "{$accountId}/media", [
            'fields' => "id,caption,permalink,comments.limit(50){{$comment},replies.limit(50){{$comment}}}",
            'limit' => 25,
        ]);

        $items = [];

        foreach ((array) ($media['data'] ?? []) as $post) {
            $postId = (string) ($post['id'] ?? '');

            foreach ((array) ($post['comments']['data'] ?? []) as $top) {
                $topId = (string) ($top['id'] ?? '');

                if ($topId === '') {
                    continue;
                }

                foreach ([$top, ...(array) ($top['replies']['data'] ?? [])] as $entry) {
                    $id = (string) ($entry['id'] ?? '');
                    $sentAt = InboxItem::time($entry['timestamp'] ?? null);

                    if ($id === '' || $sentAt->lessThan($since)) {
                        continue;
                    }

                    $fromId = (string) ($entry['from']['id'] ?? '');
                    $username = is_string($entry['from']['username'] ?? null) ? $entry['from']['username'] : (is_string($entry['username'] ?? null) ? $entry['username'] : null);

                    $items[] = new InboxItem(
                        kind: InboxKind::Comment,
                        externalId: $id,
                        sentAt: $sentAt,
                        body: (string) ($entry['text'] ?? ''),
                        author: self::inboxAuthor($fromId, $username),
                        fromSelf: $fromId === $accountId || ($username !== null && $ownHandle !== '' && strcasecmp($username, $ownHandle) === 0),
                        threadExternalId: $topId,
                        parentExternalId: $id === $topId ? null : $topId,
                        postExternalId: $postId !== '' ? $postId : null,
                        postUrl: is_string($post['permalink'] ?? null) ? $post['permalink'] : null,
                        postExcerpt: is_string($post['caption'] ?? null) ? PlatformHttp::clip($post['caption']) : null,
                        hidden: (bool) ($entry['hidden'] ?? false),
                    );
                }
            }
        }

        return $items;
    }

    /**
     * @return list<InboxItem>
     */
    private function inboxConversations(ChannelContext $ctx, CarbonImmutable $since): array
    {
        $accountId = (string) $ctx->channel->external_id;
        $ownHandle = ltrim((string) $ctx->channel->handle, '@');

        $list = $this->graphGet($ctx, 'me/conversations', [
            'platform' => 'instagram',
            'fields' => 'id,updated_time,participants,messages.limit(25){id,message,created_time,from}',
            'limit' => 25,
        ]);

        $items = [];

        foreach ((array) ($list['data'] ?? []) as $conversation) {
            $person = null;

            foreach ((array) ($conversation['participants']['data'] ?? []) as $participant) {
                $id = (string) ($participant['id'] ?? '');
                $username = is_string($participant['username'] ?? null) ? $participant['username'] : null;
                $self = $id === $accountId || ($username !== null && $ownHandle !== '' && strcasecmp($username, $ownHandle) === 0);

                if ($id !== '' && ! $self) {
                    $person = self::inboxAuthor($id, $username);
                }
            }

            if ($person === null || InboxItem::time($conversation['updated_time'] ?? null)->lessThan($since)) {
                continue;
            }

            foreach ((array) ($conversation['messages']['data'] ?? []) as $message) {
                $id = (string) ($message['id'] ?? '');
                $sentAt = InboxItem::time($message['created_time'] ?? null);

                if ($id === '' || $sentAt->lessThan($since)) {
                    continue;
                }

                $fromSelf = (string) ($message['from']['id'] ?? '') !== (string) $person->id;

                $items[] = new InboxItem(
                    kind: InboxKind::DirectMessage,
                    externalId: $id,
                    sentAt: $sentAt,
                    body: (string) ($message['message'] ?? ''),
                    author: $fromSelf ? null : $person,
                    fromSelf: $fromSelf,
                    threadExternalId: (string) $person->id,
                    participant: $person,
                    threadMeta: ['conversation_id' => (string) ($conversation['id'] ?? '')],
                );
            }
        }

        return $items;
    }
}
