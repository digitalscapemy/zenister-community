<?php

namespace App\Connectors\GoogleBusiness;

use App\Connectors\Exceptions\NotImplementedYet;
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
 * Reviews of a Google Business location (My Business API v4, `reviews`).
 *
 * A review is one conversation: the review itself, and the owner's answer.
 * Google keeps a single answer per review, so a second reply replaces the
 * first, and deleting the answer removes it. Reviews are polled; Google's
 * push notifications (Pub/Sub) are not used.
 */
trait GoogleBusinessInbox
{
    /** Google's star ratings, as numbers. */
    private const INBOX_STARS = ['ONE' => 1, 'TWO' => 2, 'THREE' => 3, 'FOUR' => 4, 'FIVE' => 5];

    public function inboxManifest(): InboxManifest
    {
        return new InboxManifest(
            kinds: [InboxKind::Review->value => [InboxManifest::REPLY, InboxManifest::DELETE]],
            pollSeconds: 900,
            replyMax: [InboxKind::Review->value => 4096],
        );
    }

    public function inboxPull(ChannelContext $ctx, InboxKind $kind, CarbonImmutable $since, array $cursor = []): InboxPage
    {
        if ($kind !== InboxKind::Review) {
            return new InboxPage;
        }

        $url = self::POSTS_API.'/'.self::postsParent($ctx).'/reviews';

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($this->accessToken($ctx))
            ->get($url, ['pageSize' => 50, 'orderBy' => 'updateTime desc']));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $items = [];

        foreach ((array) $response->json('reviews', []) as $review) {
            $id = (string) ($review['reviewId'] ?? '');
            $updatedAt = InboxItem::time($review['updateTime'] ?? $review['createTime'] ?? null);
            $reply = is_array($review['reviewReply'] ?? null) ? $review['reviewReply'] : null;
            $repliedAt = $reply === null ? null : InboxItem::time($reply['updateTime'] ?? null);

            if ($id === '' || ($updatedAt->lessThan($since) && ($repliedAt === null || $repliedAt->lessThan($since)))) {
                continue;
            }

            $anonymous = (bool) ($review['reviewer']['isAnonymous'] ?? false);
            $name = is_string($review['reviewer']['displayName'] ?? null) && ! $anonymous ? $review['reviewer']['displayName'] : null;
            $meta = ['name' => (string) ($review['name'] ?? '')];

            $items[] = new InboxItem(
                kind: InboxKind::Review,
                externalId: $id,
                sentAt: InboxItem::time($review['createTime'] ?? null),
                body: (string) ($review['comment'] ?? ''),
                author: new InboxAuthor(
                    name: $name ?? 'A Google user',
                    avatarUrl: is_string($review['reviewer']['profilePhotoUrl'] ?? null) ? $review['reviewer']['profilePhotoUrl'] : null,
                ),
                threadExternalId: $id,
                rating: self::INBOX_STARS[(string) ($review['starRating'] ?? '')] ?? null,
                threadMeta: $meta,
            );

            if ($reply !== null && $repliedAt !== null) {
                $items[] = new InboxItem(
                    kind: InboxKind::Review,
                    externalId: self::inboxReplyId($id),
                    sentAt: $repliedAt,
                    body: (string) ($reply['comment'] ?? ''),
                    fromSelf: true,
                    threadExternalId: $id,
                    parentExternalId: $id,
                    threadMeta: $meta,
                );
            }
        }

        return new InboxPage($items);
    }

    public function inboxReply(ChannelContext $ctx, InboxTarget $to, string $text): InboxSent
    {
        $url = $this->inboxReviewUrl($ctx, $to).'/reply';

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($this->accessToken($ctx))
            ->put($url, ['comment' => $text]));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return new InboxSent(self::inboxReplyId($to->threadExternalId), replaces: true);
    }

    public function inboxAct(ChannelContext $ctx, InboxTarget $item, InboxAction $action): array
    {
        // Only the owner's answer can be removed; a review belongs to its writer.
        if ($action !== InboxAction::Delete || ! $item->messageFromSelf) {
            throw new NotImplementedYet($this->label(), "the inbox action [{$action->value}] on a review");
        }

        $url = $this->inboxReviewUrl($ctx, $item).'/reply';

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->withToken($this->accessToken($ctx))->delete($url));

        if ($response->failed() && $response->status() !== 404) {
            throw $this->failure($response);
        }

        return [];
    }

    private static function inboxReplyId(string $reviewId): string
    {
        return $reviewId.':reply';
    }

    private function inboxReviewUrl(ChannelContext $ctx, InboxTarget $target): string
    {
        $name = (string) ($target->threadMeta['name'] ?? '');

        if (preg_match('~^accounts/[\w-]+/locations/[\w-]+/reviews/[\w-]+$~', $name) !== 1) {
            $name = self::postsParent($ctx).'/reviews/'.rawurlencode($target->threadExternalId);
        }

        return self::POSTS_API.'/'.$name;
    }
}
