<?php

namespace App\Connectors\LinkedIn;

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
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\PlatformHttp;
use Carbon\CarbonImmutable;

/**
 * Comments on the posts of a LinkedIn Company Page (Community Management
 * API, `socialActions`). Pages only: LinkedIn does not let an app read the
 * comments on a member's own posts (`r_member_social` is closed), so a
 * personal profile has no inbox (`channelKinds` in the manifest).
 *
 * A pull lists the Page's most recently changed posts, reads the comments
 * of each and, where LinkedIn says a comment has answers, those too.
 * LinkedIn has two levels: a comment and the replies to it. Answering
 * posts a reply under the comment as the Page; liking adds a LIKE reaction
 * as the Page. There are no webhooks for this that fit a workspace-level
 * app, so it is polled, and not often: every post is a request.
 *
 * LinkedIn gives the commenter as a URN. Names are looked up in one extra
 * request (`/rest/people`), and a comment simply has no name when LinkedIn
 * does not answer that.
 *
 * To check against a real Page before this is relied on:
 *   - `GET /rest/posts?q=author&sortBy=LAST_MODIFIED`: whether a new comment
 *     counts as a modification (else a busy old post drops out of the
 *     posts that are read),
 *   - the comment fields: `commentUrn` (or `$URN`), `actor`, `message.text`,
 *     `created.time`, `parentComment`, `commentsSummary`, `content[].url`,
 *   - reading replies with `/rest/socialActions/{commentUrn}/comments`,
 *   - creating a reply: which URN goes in the path, `object` and
 *     `parentComment`, and where the new ID comes back (`x-restli-id`),
 *   - `/rest/people?ids=List((id:…))` for commenters, and its fields,
 *   - `/rest/reactions` with a comment as `root`, and the compound key of
 *     the delete.
 */
trait LinkedInInbox
{
    /** The Page's posts whose comments are read on each pull. */
    private const INBOX_POSTS = 10;

    public function inboxManifest(): InboxManifest
    {
        return new InboxManifest(
            kinds: [InboxKind::Comment->value => [InboxManifest::REPLY, InboxManifest::LIKE]],
            pollSeconds: 900,
            scopes: [InboxKind::Comment->value => ['r_organization_social', 'w_organization_social']],
            replyMax: [InboxKind::Comment->value => 1250],
            channelKinds: ['page'],
        );
    }

    public function inboxPull(ChannelContext $ctx, InboxKind $kind, CarbonImmutable $since, array $cursor = []): InboxPage
    {
        if ($kind !== InboxKind::Comment || $ctx->channel->kind !== 'page') {
            return new InboxPage;
        }

        $url = self::API.'/rest/posts';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)
            ->withHeaders(['X-RestLi-Method' => 'FINDER'])
            ->get($url, ['q' => 'author', 'author' => self::author($ctx), 'count' => self::INBOX_POSTS, 'sortBy' => 'LAST_MODIFIED']));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $rows = [];

        foreach ((array) $response->json('elements', []) as $post) {
            $postUrn = is_array($post) && is_string($post['id'] ?? null) ? $post['id'] : '';

            if ($postUrn === '') {
                continue;
            }

            $excerpt = is_string($post['commentary'] ?? null) ? $post['commentary'] : null;

            foreach ($this->inboxComments($ctx, $postUrn) as $comment) {
                $rows[] = [$comment, $postUrn, $excerpt];

                // LinkedIn says how many answers a comment has; they are a request of their own.
                if ((int) ($comment['commentsSummary']['aggregatedTotalComments'] ?? 0) > 0 && self::inboxCommentUrn($comment) !== '') {
                    foreach ($this->inboxComments($ctx, self::inboxCommentUrn($comment)) as $reply) {
                        $rows[] = [$reply, $postUrn, $excerpt];
                    }
                }
            }
        }

        $own = self::author($ctx);
        $recent = array_values(array_filter($rows, fn (array $row) => InboxItem::time($row[0]['created']['time'] ?? null)->greaterThanOrEqualTo($since)));
        $names = $this->inboxPeople($ctx, array_map(fn (array $row) => (string) ($row[0]['actor'] ?? ''), $recent));
        $items = [];

        foreach ($recent as [$comment, $postUrn, $excerpt]) {
            $urn = self::inboxCommentUrn($comment);
            $actor = (string) ($comment['actor'] ?? '');

            if ($urn === '') {
                continue;
            }

            $parent = is_string($comment['parentComment'] ?? null) && $comment['parentComment'] !== '' ? $comment['parentComment'] : null;
            $object = is_string($comment['object'] ?? null) ? $comment['object'] : $postUrn;
            $attachments = [];

            foreach ((array) ($comment['content'] ?? []) as $content) {
                if (is_string($content['url'] ?? null) && $content['url'] !== '') {
                    $attachments[] = ['type' => strtolower((string) ($content['type'] ?? 'image')), 'url' => $content['url']];
                }
            }

            $items[] = new InboxItem(
                kind: InboxKind::Comment,
                externalId: $urn,
                sentAt: InboxItem::time($comment['created']['time'] ?? null),
                body: (string) ($comment['message']['text'] ?? ''),
                author: $names[$actor] ?? new InboxAuthor(id: $actor !== '' ? $actor : null),
                fromSelf: $actor === $own,
                threadExternalId: $parent ?? $urn,
                parentExternalId: $parent,
                attachments: $attachments,
                postExternalId: $postUrn,
                postUrl: "https://www.linkedin.com/feed/update/{$postUrn}/",
                postExcerpt: $excerpt,
                url: "https://www.linkedin.com/feed/update/{$object}/",
                threadMeta: ['post_urn' => $postUrn, 'object' => $object],
            );
        }

        return new InboxPage($items);
    }

    public function inboxReply(ChannelContext $ctx, InboxTarget $to, string $text): InboxSent
    {
        // Two levels only: an answer always hangs under the comment that opened the conversation.
        $comment = $to->threadExternalId;
        $object = $to->threadMeta['object'] ?? $to->threadMeta['post_urn'] ?? $to->postExternalId;

        if (! str_starts_with($comment, 'urn:li:comment:') || ! is_string($object) || $object === '') {
            throw new PermanentError('This comment can no longer be answered from here. Answer it on LinkedIn.', 'destination_not_found');
        }

        $url = self::API.'/rest/socialActions/'.rawurlencode($comment).'/comments';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, [
            'actor' => self::author($ctx),
            'object' => $object,
            'parentComment' => $comment,
            'message' => ['text' => $text],
        ]));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $body = (array) $response->json();
        $urn = self::inboxCommentUrn($body);

        if ($urn === '') {
            $id = (string) ($body['id'] ?? $response->header('x-restli-id'));
            $urn = str_starts_with($id, 'urn:li:comment:') ? $id : ($id !== '' ? "urn:li:comment:({$object},{$id})" : '');
        }

        return new InboxSent($urn !== '' ? $urn : null, "https://www.linkedin.com/feed/update/{$object}/");
    }

    public function inboxAct(ChannelContext $ctx, InboxTarget $item, InboxAction $action): array
    {
        $urn = $item->messageExternalId;

        if ($urn === null || ! in_array($action, [InboxAction::Like, InboxAction::Unlike], true)) {
            throw new NotImplementedYet($this->label(), "the inbox action [{$action->value}]");
        }

        $actor = self::author($ctx);

        if ($action === InboxAction::Like) {
            $url = self::API.'/rest/reactions?actor='.rawurlencode($actor);

            $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, ['root' => $urn, 'reactionType' => 'LIKE']));
        } else {
            $url = self::API.'/rest/reactions/(actor:'.rawurlencode($actor).',entity:'.rawurlencode($urn).')';

            $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->delete($url));
        }

        // Liking what is liked already, or taking back a like that is gone, is done.
        if ($response->failed() && ! in_array($response->status(), [404, 409], true)) {
            throw $this->failure($response);
        }

        return [];
    }

    /**
     * The comments under a post, or the answers under a comment.
     *
     * @return list<array<string, mixed>>
     */
    private function inboxComments(ChannelContext $ctx, string $urn): array
    {
        $url = self::API.'/rest/socialActions/'.rawurlencode($urn).'/comments';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->get($url, ['count' => 50]));

        // A post without comments, or one that was deleted meanwhile.
        if ($response->status() === 404) {
            return [];
        }

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return array_values(array_filter((array) $response->json('elements', []), 'is_array'));
    }

    /**
     * The names of the members who commented, by URN. Left empty when
     * LinkedIn does not tell: a comment without a name is still a comment.
     *
     * @param  list<string>  $actors
     * @return array<string, InboxAuthor>
     */
    private function inboxPeople(ChannelContext $ctx, array $actors): array
    {
        $ids = [];

        foreach (array_unique($actors) as $actor) {
            if (str_starts_with($actor, 'urn:li:person:')) {
                $ids[self::urnId($actor)] = $actor;
            }
        }

        if ($ids === []) {
            return [];
        }

        try {
            // Rest.li list syntax: the brackets must reach LinkedIn as they are.
            $url = self::API.'/rest/people?ids=List('.implode(',', array_map(fn (string $id) => '(id:'.rawurlencode($id).')', array_keys(array_slice($ids, 0, 50, true)))).')';

            $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->get($url));
        } catch (\Throwable) {
            return [];
        }

        if ($response->failed()) {
            return [];
        }

        $people = [];

        foreach ((array) $response->json('results', []) as $key => $person) {
            $id = is_array($person) && is_string($person['id'] ?? null) ? $person['id'] : trim((string) preg_replace('/^\(id:|\)$/', '', (string) $key));
            $urn = $ids[$id] ?? null;

            if ($urn === null || ! is_array($person)) {
                continue;
            }

            $name = trim(($person['localizedFirstName'] ?? '').' '.($person['localizedLastName'] ?? ''));
            $vanity = is_string($person['vanityName'] ?? null) && $person['vanityName'] !== '' ? $person['vanityName'] : null;

            $people[$urn] = new InboxAuthor(
                id: $urn,
                name: $name !== '' ? $name : null,
                handle: $vanity,
                profileUrl: $vanity !== null ? "https://www.linkedin.com/in/{$vanity}/" : null,
            );
        }

        return $people;
    }

    /**
     * @param  array<string, mixed>  $comment
     */
    private static function inboxCommentUrn(array $comment): string
    {
        foreach (['commentUrn', '$URN'] as $key) {
            if (is_string($comment[$key] ?? null) && str_starts_with($comment[$key], 'urn:li:comment:')) {
                return $comment[$key];
            }
        }

        $id = (string) ($comment['id'] ?? '');
        $object = (string) ($comment['object'] ?? '');

        return match (true) {
            str_starts_with($id, 'urn:li:comment:') => $id,
            $id !== '' && $object !== '' => "urn:li:comment:({$object},{$id})",
            default => '',
        };
    }
}
