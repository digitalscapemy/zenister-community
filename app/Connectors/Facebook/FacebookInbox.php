<?php

namespace App\Connectors\Facebook;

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
 * The inbox of a Facebook Page: comments on its posts and Messenger
 * conversations.
 *
 * Comments are read from the Page's 25 newest posts in one call. A
 * conversation is named after the top level comment; its replies hang
 * under it.
 *
 * Messenger conversations are named after the person's page-scoped ID,
 * which is what a webhook event carries and what a reply is addressed to.
 * Meta only accepts a reply within 24 hours of the person's last message.
 *
 * Webhooks: the Page object's `feed` and `messages` fields. The Page has to
 * be subscribed to the app once (`subscribeWebhook`).
 */
trait FacebookInbox
{
    public function inboxManifest(): InboxManifest
    {
        return new InboxManifest(
            kinds: [
                InboxKind::Comment->value => [InboxManifest::REPLY, InboxManifest::LIKE, InboxManifest::HIDE, InboxManifest::DELETE],
                InboxKind::DirectMessage->value => [InboxManifest::REPLY],
            ],
            webhook: true,
            scopes: [
                InboxKind::Comment->value => ['pages_manage_engagement', 'pages_read_user_content'],
                InboxKind::DirectMessage->value => ['pages_messaging'],
            ],
            replyWindows: [InboxKind::DirectMessage->value => 86400],
            replyMax: [InboxKind::Comment->value => 8000, InboxKind::DirectMessage->value => 2000],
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
            $sent = $this->graphPost($ctx, "{$ctx->channel->external_id}/messages", [
                'recipient' => ['id' => $to->participantId ?? $to->threadExternalId],
                'messaging_type' => 'RESPONSE',
                'message' => ['text' => $text],
            ]);

            return new InboxSent(is_string($sent['message_id'] ?? null) ? $sent['message_id'] : null);
        }

        $sent = $this->graphPost($ctx, "{$to->threadExternalId}/comments", ['message' => $text]);

        return new InboxSent(is_string($sent['id'] ?? null) ? $sent['id'] : null);
    }

    public function inboxAct(ChannelContext $ctx, InboxTarget $item, InboxAction $action): array
    {
        $id = $item->messageExternalId;

        if ($item->kind !== InboxKind::Comment || $id === null) {
            throw new NotImplementedYet(self::LABEL, "the inbox action [{$action->value}] here");
        }

        match ($action) {
            InboxAction::Like => $this->graphPost($ctx, "{$id}/likes", []),
            InboxAction::Unlike => MetaGraph::delete(self::LABEL, $this->url($ctx, "{$id}/likes"), $this->accessToken($ctx), $this->secret($ctx)),
            InboxAction::Hide => $this->graphPost($ctx, $id, ['is_hidden' => 'true']),
            InboxAction::Unhide => $this->graphPost($ctx, $id, ['is_hidden' => 'false']),
            InboxAction::Delete => MetaGraph::delete(self::LABEL, $this->url($ctx, $id), $this->accessToken($ctx), $this->secret($ctx)),
        };

        return [];
    }

    public function parseWebhook(array $payload): array
    {
        if (($payload['object'] ?? null) !== 'page') {
            return [];
        }

        $events = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            $pageId = is_array($entry) ? (string) ($entry['id'] ?? '') : '';

            if (! is_array($entry) || $pageId === '') {
                continue;
            }

            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = is_array($change) ? ($change['value'] ?? null) : null;

                if (! is_array($value) || ($change['field'] ?? null) !== 'feed' || ($value['item'] ?? null) !== 'comment') {
                    continue;
                }

                $event = self::inboxCommentEvent($pageId, $value);

                if ($event !== null) {
                    $events[] = $event;
                }
            }

            array_push($events, ...MetaWebhooks::messages($entry, $pageId));
        }

        return $events;
    }

    public function subscribeWebhook(ChannelContext $ctx): void
    {
        $this->graphPost($ctx, "{$ctx->channel->external_id}/subscribed_apps", ['subscribed_fields' => 'feed,messages']);
    }

    /**
     * @param  array<string, mixed>  $value  A `feed` change about a comment.
     */
    private static function inboxCommentEvent(string $pageId, array $value): ?InboxEvent
    {
        $id = (string) ($value['comment_id'] ?? '');
        $verb = (string) ($value['verb'] ?? '');

        if ($id === '') {
            return null;
        }

        if ($verb === 'remove') {
            return InboxEvent::item($pageId, InboxItem::removed(InboxKind::Comment, $id));
        }

        if (! in_array($verb, ['add', 'edited'], true)) {
            // Hidden, unhidden: read the state back.
            return InboxEvent::refresh($pageId, InboxKind::Comment);
        }

        $postId = (string) ($value['post_id'] ?? '');
        $parentId = (string) ($value['parent_id'] ?? '');
        // A top level comment names the post as its parent.
        $topLevel = $parentId === '' || $parentId === $postId;
        $fromId = (string) ($value['from']['id'] ?? '');

        return InboxEvent::item($pageId, new InboxItem(
            kind: InboxKind::Comment,
            externalId: $id,
            sentAt: InboxItem::time($value['created_time'] ?? null),
            body: (string) ($value['message'] ?? ''),
            author: new InboxAuthor(id: $fromId !== '' ? $fromId : null, name: is_string($value['from']['name'] ?? null) ? $value['from']['name'] : null),
            fromSelf: $fromId === $pageId,
            threadExternalId: $topLevel ? $id : $parentId,
            parentExternalId: $topLevel ? null : $parentId,
            attachments: is_string($value['photo'] ?? null) ? [['type' => 'image', 'url' => $value['photo']]] : [],
            postExternalId: $postId !== '' ? $postId : null,
            postUrl: $postId !== '' ? 'https://www.facebook.com/'.$postId : null,
        ));
    }

    /**
     * @return list<InboxItem>
     */
    private function inboxComments(ChannelContext $ctx, CarbonImmutable $since): array
    {
        $pageId = (string) $ctx->channel->external_id;

        $feed = $this->graphGet($ctx, "{$pageId}/feed", [
            'fields' => 'id,message,permalink_url,comments.filter(stream).order(reverse_chronological).limit(50)'
                .'{id,message,created_time,from{id,name,picture{url}},parent{id},is_hidden,user_likes,permalink_url,attachment{type,url,media{image{src}}}}',
            'limit' => 25,
        ]);

        $items = [];

        foreach ((array) ($feed['data'] ?? []) as $post) {
            $postId = (string) ($post['id'] ?? '');

            foreach ((array) ($post['comments']['data'] ?? []) as $comment) {
                $id = (string) ($comment['id'] ?? '');
                $sentAt = InboxItem::time($comment['created_time'] ?? null);

                if ($id === '' || $sentAt->lessThan($since)) {
                    continue;
                }

                $fromId = (string) ($comment['from']['id'] ?? '');
                $parentId = (string) ($comment['parent']['id'] ?? '');
                $image = $comment['attachment']['media']['image']['src'] ?? null;

                $items[] = new InboxItem(
                    kind: InboxKind::Comment,
                    externalId: $id,
                    sentAt: $sentAt,
                    body: (string) ($comment['message'] ?? ''),
                    author: new InboxAuthor(
                        id: $fromId !== '' ? $fromId : null,
                        name: is_string($comment['from']['name'] ?? null) ? $comment['from']['name'] : null,
                        avatarUrl: is_string($comment['from']['picture']['data']['url'] ?? null) ? $comment['from']['picture']['data']['url'] : null,
                    ),
                    fromSelf: $fromId === $pageId,
                    threadExternalId: $parentId !== '' ? $parentId : $id,
                    parentExternalId: $parentId !== '' ? $parentId : null,
                    attachments: is_string($image) ? [['type' => 'image', 'url' => $image]] : [],
                    postExternalId: $postId !== '' ? $postId : null,
                    postUrl: is_string($post['permalink_url'] ?? null) ? $post['permalink_url'] : null,
                    postExcerpt: is_string($post['message'] ?? null) ? PlatformHttp::clip($post['message']) : null,
                    url: is_string($comment['permalink_url'] ?? null) ? $comment['permalink_url'] : null,
                    hidden: (bool) ($comment['is_hidden'] ?? false),
                    liked: (bool) ($comment['user_likes'] ?? false),
                );
            }
        }

        return $items;
    }

    /**
     * @return list<InboxItem>
     */
    private function inboxConversations(ChannelContext $ctx, CarbonImmutable $since): array
    {
        $pageId = (string) $ctx->channel->external_id;

        $list = $this->graphGet($ctx, "{$pageId}/conversations", [
            'platform' => 'messenger',
            'fields' => 'id,updated_time,link,participants,messages.limit(25){id,message,created_time,from,attachments{mime_type,image_data{url},file_url}}',
            'limit' => 25,
        ]);

        $items = [];

        foreach ((array) ($list['data'] ?? []) as $conversation) {
            $person = null;

            foreach ((array) ($conversation['participants']['data'] ?? []) as $participant) {
                if ((string) ($participant['id'] ?? '') !== $pageId && ($participant['id'] ?? '') !== '') {
                    $person = new InboxAuthor(id: (string) $participant['id'], name: is_string($participant['name'] ?? null) ? $participant['name'] : null);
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

                $fromSelf = (string) ($message['from']['id'] ?? '') === $pageId;
                $attachments = [];

                foreach ((array) ($message['attachments']['data'] ?? []) as $attachment) {
                    $url = $attachment['image_data']['url'] ?? $attachment['file_url'] ?? null;

                    if (is_string($url) && $url !== '') {
                        $attachments[] = ['type' => isset($attachment['image_data']) ? 'image' : 'file', 'url' => $url];
                    }
                }

                $items[] = new InboxItem(
                    kind: InboxKind::DirectMessage,
                    externalId: $id,
                    sentAt: $sentAt,
                    body: (string) ($message['message'] ?? ''),
                    author: $fromSelf ? null : $person,
                    fromSelf: $fromSelf,
                    threadExternalId: (string) $person->id,
                    participant: $person,
                    attachments: $attachments,
                    threadMeta: ['conversation_id' => (string) ($conversation['id'] ?? '')],
                );
            }
        }

        return $items;
    }
}
