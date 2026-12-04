<?php

namespace App\Connectors\Bluesky;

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
 * Replies to and mentions of a Bluesky account, read from its
 * notifications (`app.bsky.notification.listNotifications`).
 *
 * A reply to one of the account's posts is a comment; a post that names
 * the account (or quotes one of its posts) is a mention. Each starts a
 * conversation; a later reply to something already in a conversation joins
 * it. Answering writes a reply post, liking writes a like record. Bluesky
 * has no hide, and nobody can delete another account's post. Polled: there
 * are no webhooks. Direct messages (chat.bsky) are not read.
 */
trait BlueskyInbox
{
    public function inboxManifest(): InboxManifest
    {
        return new InboxManifest(
            kinds: [
                InboxKind::Comment->value => [InboxManifest::REPLY, InboxManifest::LIKE],
                InboxKind::Mention->value => [InboxManifest::REPLY, InboxManifest::LIKE],
            ],
            pollSeconds: 180,
            replyMax: [InboxKind::Comment->value => 300, InboxKind::Mention->value => 300],
        );
    }

    public function inboxPull(ChannelContext $ctx, InboxKind $kind, CarbonImmutable $since, array $cursor = []): InboxPage
    {
        $reasons = match ($kind) {
            InboxKind::Comment => ['reply'],
            InboxKind::Mention => ['mention', 'quote'],
            default => [],
        };

        if ($reasons === []) {
            return new InboxPage;
        }

        $url = $this->service($ctx).'/xrpc/app.bsky.notification.listNotifications';

        // `reasons` repeats in the query string, which an array would not do.
        $query = 'limit=50'.implode('', array_map(fn (string $reason) => '&reasons='.$reason, $reasons));

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)
            ->withToken($this->accessToken($ctx))
            ->get($url.'?'.$query));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $items = [];

        foreach ((array) $response->json('notifications', []) as $notification) {
            $uri = (string) ($notification['uri'] ?? '');
            $record = (array) ($notification['record'] ?? []);
            $sentAt = InboxItem::time($record['createdAt'] ?? $notification['indexedAt'] ?? null);

            if ($uri === '' || ! in_array($notification['reason'] ?? null, $reasons, true) || $sentAt->lessThan($since)) {
                continue;
            }

            $author = (array) ($notification['author'] ?? []);
            $handle = (string) ($author['handle'] ?? '');
            $did = (string) ($author['did'] ?? '');
            $cid = (string) ($notification['cid'] ?? '');
            $parent = is_array($record['reply']['parent'] ?? null) ? $record['reply']['parent'] : null;
            $root = is_array($record['reply']['root'] ?? null) ? $record['reply']['root'] : ['uri' => $uri, 'cid' => $cid];
            $subject = is_string($notification['reasonSubject'] ?? null) ? $notification['reasonSubject'] : null;

            $items[] = new InboxItem(
                kind: $kind,
                externalId: $uri,
                sentAt: $sentAt,
                body: (string) ($record['text'] ?? ''),
                author: new InboxAuthor(
                    id: $did !== '' ? $did : null,
                    name: is_string($author['displayName'] ?? null) && $author['displayName'] !== '' ? $author['displayName'] : ($handle !== '' ? $handle : null),
                    handle: $handle !== '' ? "@{$handle}" : null,
                    avatarUrl: is_string($author['avatar'] ?? null) ? $author['avatar'] : null,
                    profileUrl: $handle !== '' ? "https://bsky.app/profile/{$handle}" : null,
                ),
                parentExternalId: is_string($parent['uri'] ?? null) ? $parent['uri'] : null,
                postExternalId: $kind === InboxKind::Comment ? ($subject ?? (is_string($root['uri'] ?? null) ? $root['uri'] : null)) : null,
                postUrl: $kind === InboxKind::Comment && $subject !== null ? self::inboxPostUrl($subject) : null,
                url: self::inboxPostUrl($uri, $handle),
                meta: ['cid' => $cid, 'root' => ['uri' => (string) ($root['uri'] ?? $uri), 'cid' => (string) ($root['cid'] ?? $cid)]],
            );
        }

        return new InboxPage($items);
    }

    public function inboxReply(ChannelContext $ctx, InboxTarget $to, string $text): InboxSent
    {
        $parentUri = $to->messageExternalId ?? $to->threadExternalId;
        $parentCid = (string) ($to->messageMeta['cid'] ?? '');

        if ($parentCid === '') {
            throw new PermanentError('This Bluesky post can no longer be answered from here. Open it on Bluesky.', 'not_found');
        }

        $root = is_array($to->messageMeta['root'] ?? null) && ($to->messageMeta['root']['uri'] ?? '') !== ''
            ? ['uri' => (string) $to->messageMeta['root']['uri'], 'cid' => (string) ($to->messageMeta['root']['cid'] ?? '')]
            : ['uri' => $parentUri, 'cid' => $parentCid];

        $record = [
            '$type' => 'app.bsky.feed.post',
            'text' => $text,
            'createdAt' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'reply' => ['root' => $root, 'parent' => ['uri' => $parentUri, 'cid' => $parentCid]],
        ];

        $facets = self::linkFacets($text);

        if ($facets !== []) {
            $record['facets'] = $facets;
        }

        $created = $this->inboxCreateRecord($ctx, 'app.bsky.feed.post', $record);
        $uri = (string) ($created['uri'] ?? '');

        return new InboxSent(
            externalId: $uri !== '' ? $uri : null,
            url: $uri !== '' ? self::inboxPostUrl($uri) : null,
            meta: ['cid' => (string) ($created['cid'] ?? ''), 'root' => $root],
        );
    }

    public function inboxAct(ChannelContext $ctx, InboxTarget $item, InboxAction $action): array
    {
        $uri = $item->messageExternalId;

        if ($uri === null) {
            throw new NotImplementedYet(self::LABEL, "the inbox action [{$action->value}]");
        }

        if ($action === InboxAction::Like) {
            $like = $this->inboxCreateRecord($ctx, 'app.bsky.feed.like', [
                '$type' => 'app.bsky.feed.like',
                'subject' => ['uri' => $uri, 'cid' => (string) ($item->messageMeta['cid'] ?? '')],
                'createdAt' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            ]);

            return ['like_uri' => (string) ($like['uri'] ?? '')];
        }

        if ($action === InboxAction::Unlike) {
            $likeUri = (string) ($item->messageMeta['like_uri'] ?? '');

            if ($likeUri !== '') {
                $this->inboxDeleteRecord($ctx, 'app.bsky.feed.like', $likeUri);
            }

            return ['like_uri' => null];
        }

        throw new NotImplementedYet(self::LABEL, "the inbox action [{$action->value}]");
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function inboxCreateRecord(ChannelContext $ctx, string $collection, array $record): array
    {
        $url = $this->service($ctx).'/xrpc/com.atproto.repo.createRecord';

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)
            ->withToken($this->accessToken($ctx))
            ->post($url, ['repo' => $ctx->channel->external_id, 'collection' => $collection, 'record' => $record]));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return (array) ($response->json() ?? []);
    }

    private function inboxDeleteRecord(ChannelContext $ctx, string $collection, string $uri): void
    {
        $url = $this->service($ctx).'/xrpc/com.atproto.repo.deleteRecord';

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)
            ->withToken($this->accessToken($ctx))
            ->post($url, ['repo' => $ctx->channel->external_id, 'collection' => $collection, 'rkey' => self::rkey($uri)]));

        if ($response->failed()) {
            throw $this->failure($response);
        }
    }

    /**
     * The public address of a post, from its `at://did/collection/rkey` URI.
     */
    private static function inboxPostUrl(string $uri, string $handle = ''): ?string
    {
        if (preg_match('~^at://([^/]+)/app\.bsky\.feed\.post/([^/]+)$~', $uri, $match) !== 1) {
            return null;
        }

        return 'https://bsky.app/profile/'.($handle !== '' ? $handle : $match[1]).'/post/'.$match[2];
    }
}
