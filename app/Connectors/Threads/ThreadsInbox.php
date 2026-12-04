<?php

namespace App\Connectors\Threads;

use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Inbox\InboxAction;
use App\Connectors\Inbox\InboxAuthor;
use App\Connectors\Inbox\InboxItem;
use App\Connectors\Inbox\InboxKind;
use App\Connectors\Inbox\InboxManifest;
use App\Connectors\Inbox\InboxPage;
use App\Connectors\Inbox\InboxSent;
use App\Connectors\Inbox\InboxTarget;
use App\Connectors\OAuth\MetaGraph;
use App\Connectors\Runtime\ChannelContext;
use Carbon\CarbonImmutable;

/**
 * What people write to a Threads account (Threads API):
 *
 *   - comments   replies under the account's own posts: the newest posts
 *                are listed (`/{user}/threads`) and the whole conversation
 *                of each is read (`/{post}/conversation`),
 *   - mentions   posts by others that name the account (`/{user}/mentions`).
 *
 * Answering publishes a reply the way a post is published: a container
 * with `reply_to_id`, then `threads_publish`. Hiding uses `manage_reply`
 * and only works on replies under the account's own posts. Threads has no
 * like through the API and no direct messages. Polled: the Threads
 * webhooks (replies, mentions) need an app-level subscription that is not
 * set up.
 *
 * Threads only tells a username about the person, no name and no picture.
 *
 * To check against a real account before this is relied on:
 *   - the field names of `/{post}/conversation` (`username`, `replied_to`,
 *     `root_post`, `hide_status`, `is_reply_owned_by_me`) and whether
 *     `reverse=false` lists the newest reply first,
 *   - that `/{user}/mentions` exists for the app (it needs
 *     `threads_manage_mentions`, a permission with its own review) and
 *     its fields,
 *   - `manage_reply` with `hide=false` to show a reply again,
 *   - `media_url` on a reply with a picture or a video, and how long the
 *     address lives.
 */
trait ThreadsInbox
{
    /** Own posts whose conversation is read on each pull. */
    private const INBOX_POSTS = 10;

    /** Pages of a post's conversation read on each pull, 50 replies each. */
    private const INBOX_CONVERSATION_PAGES = 4;

    private const INBOX_REPLY_FIELDS = 'id,text,timestamp,username,permalink,media_type,media_url,thumbnail_url,root_post,replied_to,hide_status,is_reply_owned_by_me';

    public function inboxManifest(): InboxManifest
    {
        return new InboxManifest(
            kinds: [
                InboxKind::Comment->value => [InboxManifest::REPLY, InboxManifest::HIDE],
                InboxKind::Mention->value => [InboxManifest::REPLY],
            ],
            pollSeconds: 600,
            scopes: [
                InboxKind::Comment->value => ['threads_read_replies', 'threads_manage_replies'],
                InboxKind::Mention->value => ['threads_manage_mentions'],
            ],
            replyMax: [InboxKind::Comment->value => self::TEXT_MAX, InboxKind::Mention->value => self::TEXT_MAX],
        );
    }

    public function inboxPull(ChannelContext $ctx, InboxKind $kind, CarbonImmutable $since, array $cursor = []): InboxPage
    {
        return match ($kind) {
            InboxKind::Comment => new InboxPage($this->inboxReplies($ctx, $since)),
            InboxKind::Mention => new InboxPage($this->inboxMentions($ctx, $since)),
            default => new InboxPage,
        };
    }

    public function inboxReply(ChannelContext $ctx, InboxTarget $to, string $text): InboxSent
    {
        $replyTo = $to->messageExternalId ?? $to->threadExternalId;

        if ($replyTo === null || $replyTo === '') {
            throw new PermanentError('This Threads conversation has no reply to answer.', 'platform_rejected');
        }

        $id = $this->publishReply($ctx, $replyTo, $text);

        return new InboxSent($id, $this->permalink($ctx, $id));
    }

    public function inboxAct(ChannelContext $ctx, InboxTarget $item, InboxAction $action): array
    {
        $id = $item->messageExternalId;

        if ($id === null || ! in_array($action, [InboxAction::Hide, InboxAction::Unhide], true)) {
            throw new NotImplementedYet(self::LABEL, "the inbox action [{$action->value}]");
        }

        MetaGraph::post(self::LABEL, $this->url($ctx, "{$id}/manage_reply"), $this->accessToken($ctx), [
            'hide' => $action === InboxAction::Hide ? 'true' : 'false',
        ]);

        return [];
    }

    /**
     * Replies under the account's newest posts, every level of them.
     *
     * @return list<InboxItem>
     */
    private function inboxReplies(ChannelContext $ctx, CarbonImmutable $since): array
    {
        $token = $this->accessToken($ctx);

        $posts = MetaGraph::get(self::LABEL, $this->url($ctx, "{$ctx->channel->external_id}/threads"), $token, [
            'fields' => 'id,text,permalink,timestamp',
            'limit' => self::INBOX_POSTS,
        ]);

        $items = [];

        foreach ((array) ($posts['data'] ?? []) as $post) {
            $postId = is_array($post) ? (string) ($post['id'] ?? '') : '';

            if ($postId === '') {
                continue;
            }

            $replies = $this->conversation($ctx, $token, $postId);

            // Who answers whom, to find the reply directly under the post that each one hangs from.
            $parents = [];

            foreach ($replies as $reply) {
                $parents[(string) ($reply['id'] ?? '')] = (string) ($reply['replied_to']['id'] ?? '');
            }

            foreach ($replies as $reply) {
                $id = (string) ($reply['id'] ?? '');
                $sentAt = InboxItem::time($reply['timestamp'] ?? null);

                if ($id === '' || $sentAt->lessThan($since)) {
                    continue;
                }

                $parent = $parents[$id] ?? '';
                $top = $id;

                for ($hops = 0; $hops < 50 && isset($parents[$top]) && $parents[$top] !== '' && $parents[$top] !== $postId; $hops++) {
                    $top = $parents[$top];
                }

                // A parent that is not on this page: the conversation is found through it when it is stored.
                $resolved = ($parents[$top] ?? '') === $postId || ($parents[$top] ?? '') === '';

                $items[] = $this->inboxItem($ctx, InboxKind::Comment, $reply, $sentAt, [
                    'threadExternalId' => $resolved ? $top : null,
                    'parentExternalId' => $parent !== '' && $parent !== $postId ? $parent : null,
                    'postExternalId' => $postId,
                    'postUrl' => is_string($post['permalink'] ?? null) ? $post['permalink'] : null,
                    'postExcerpt' => is_string($post['text'] ?? null) ? $post['text'] : null,
                ]);
            }
        }

        return $items;
    }

    /**
     * Every reply under a post, at every level, a few pages of them.
     *
     * @return list<array<string, mixed>>
     */
    private function conversation(ChannelContext $ctx, string $token, string $postId): array
    {
        $replies = [];
        $after = null;

        for ($page = 0; $page < self::INBOX_CONVERSATION_PAGES; $page++) {
            $answer = MetaGraph::get(self::LABEL, $this->url($ctx, "{$postId}/conversation"), $token, array_filter([
                'fields' => self::INBOX_REPLY_FIELDS,
                'reverse' => 'false',
                'limit' => 50,
                'after' => $after,
            ]));

            array_push($replies, ...array_values(array_filter((array) ($answer['data'] ?? []), 'is_array')));

            $after = $answer['paging']['cursors']['after'] ?? null;

            if (! is_string($answer['paging']['next'] ?? null) || ! is_string($after) || $after === '') {
                break;
            }
        }

        return $replies;
    }

    /**
     * @return list<InboxItem>
     */
    private function inboxMentions(ChannelContext $ctx, CarbonImmutable $since): array
    {
        $mentions = MetaGraph::get(self::LABEL, $this->url($ctx, "{$ctx->channel->external_id}/mentions"), $this->accessToken($ctx), [
            'fields' => 'id,text,timestamp,username,permalink,media_type,media_url,thumbnail_url',
            'since' => $since->getTimestamp(),
            'limit' => 50,
        ]);

        $items = [];

        foreach ((array) ($mentions['data'] ?? []) as $mention) {
            $sentAt = is_array($mention) ? InboxItem::time($mention['timestamp'] ?? null) : null;

            if (! is_array($mention) || $sentAt === null || (string) ($mention['id'] ?? '') === '' || $sentAt->lessThan($since)) {
                continue;
            }

            $item = $this->inboxItem($ctx, InboxKind::Mention, $mention, $sentAt, ['threadExternalId' => (string) $mention['id']]);

            if (! $item->fromSelf) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $reply  A reply or a mention as Threads returns it.
     * @param  array{threadExternalId?: string|null, parentExternalId?: string|null, postExternalId?: string|null, postUrl?: string|null, postExcerpt?: string|null}  $where
     */
    private function inboxItem(ChannelContext $ctx, InboxKind $kind, array $reply, CarbonImmutable $sentAt, array $where): InboxItem
    {
        $username = ltrim((string) ($reply['username'] ?? ''), '@');
        $own = ltrim((string) $ctx->channel->handle, '@');
        $mediaUrl = is_string($reply['media_url'] ?? null) && $reply['media_url'] !== '' ? $reply['media_url'] : null;
        $attachments = [];

        if ($mediaUrl !== null) {
            $attachment = ['type' => ($reply['media_type'] ?? null) === 'VIDEO' ? 'video' : 'image', 'url' => $mediaUrl];

            if (is_string($reply['thumbnail_url'] ?? null) && $reply['thumbnail_url'] !== '') {
                $attachment['preview_url'] = $reply['thumbnail_url'];
            }

            $attachments[] = $attachment;
        }

        return new InboxItem(
            kind: $kind,
            externalId: (string) ($reply['id'] ?? ''),
            sentAt: $sentAt,
            body: (string) ($reply['text'] ?? ''),
            author: new InboxAuthor(
                id: $username !== '' ? $username : null,
                name: $username !== '' ? $username : null,
                handle: $username !== '' ? "@{$username}" : null,
                profileUrl: $username !== '' ? "https://www.threads.net/@{$username}" : null,
            ),
            fromSelf: ($reply['is_reply_owned_by_me'] ?? false) === true || ($username !== '' && strcasecmp($username, $own) === 0),
            threadExternalId: $where['threadExternalId'] ?? null,
            parentExternalId: $where['parentExternalId'] ?? null,
            attachments: $attachments,
            postExternalId: $where['postExternalId'] ?? null,
            postUrl: $where['postUrl'] ?? null,
            postExcerpt: $where['postExcerpt'] ?? null,
            url: is_string($reply['permalink'] ?? null) ? $reply['permalink'] : null,
            hidden: isset($reply['hide_status']) ? in_array($reply['hide_status'], ['HIDDEN', 'COVERED', 'BLOCKED', 'RESTRICTED'], true) : null,
        );
    }
}
