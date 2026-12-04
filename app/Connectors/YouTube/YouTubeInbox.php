<?php

namespace App\Connectors\YouTube;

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
 * Comments on a YouTube channel's videos (Data API v3, `commentThreads`).
 *
 * One call lists the newest comment threads of every video of the channel,
 * each with the replies YouTube includes. Threads come newest first by the
 * time of the top comment, so a new reply under an old comment is only seen
 * while its thread is still on the pages that are read.
 *
 * Hide holds a comment for review, unhide publishes it again. Delete removes
 * the channel's own comment and rejects anyone else's (what "Remove" does in
 * YouTube Studio). YouTube has no webhooks for comments: this is polled, and
 * each call costs quota, so not too often.
 */
trait YouTubeInbox
{
    public function inboxManifest(): InboxManifest
    {
        return new InboxManifest(
            kinds: [InboxKind::Comment->value => [InboxManifest::REPLY, InboxManifest::HIDE, InboxManifest::DELETE]],
            pollSeconds: 600,
            replyMax: [InboxKind::Comment->value => 10000],
        );
    }

    public function inboxPull(ChannelContext $ctx, InboxKind $kind, CarbonImmutable $since, array $cursor = []): InboxPage
    {
        if ($kind !== InboxKind::Comment) {
            return new InboxPage;
        }

        $channelId = (string) $ctx->channel->external_id;
        $items = [];
        $pageToken = null;

        // 50 threads a call; three calls reach far enough back between two pulls.
        for ($page = 0; $page < 3; $page++) {
            $list = $this->get($ctx, self::API.'/commentThreads', array_filter([
                'part' => 'snippet,replies',
                'allThreadsRelatedToChannelId' => $channelId,
                'order' => 'time',
                'maxResults' => 50,
                'textFormat' => 'plainText',
                'pageToken' => $pageToken,
            ]));

            $reachedOld = false;

            foreach ((array) ($list['items'] ?? []) as $thread) {
                $top = $thread['snippet']['topLevelComment'] ?? null;
                $threadId = is_array($top) ? (string) ($top['id'] ?? '') : '';

                if (! is_array($top) || $threadId === '') {
                    continue;
                }

                $videoId = (string) ($thread['snippet']['videoId'] ?? $top['snippet']['videoId'] ?? '');
                $newest = InboxItem::time($top['snippet']['publishedAt'] ?? null);
                $comments = [$top, ...(array) ($thread['replies']['comments'] ?? [])];

                foreach ($comments as $comment) {
                    $id = (string) ($comment['id'] ?? '');
                    $snippet = (array) ($comment['snippet'] ?? []);
                    $sentAt = InboxItem::time($snippet['publishedAt'] ?? null);
                    $newest = $sentAt->greaterThan($newest) ? $sentAt : $newest;

                    if ($id === '' || $sentAt->lessThan($since)) {
                        continue;
                    }

                    $authorId = (string) ($snippet['authorChannelId']['value'] ?? '');

                    $items[] = new InboxItem(
                        kind: InboxKind::Comment,
                        externalId: $id,
                        sentAt: $sentAt,
                        body: (string) ($snippet['textOriginal'] ?? $snippet['textDisplay'] ?? ''),
                        author: new InboxAuthor(
                            id: $authorId !== '' ? $authorId : null,
                            name: is_string($snippet['authorDisplayName'] ?? null) ? $snippet['authorDisplayName'] : null,
                            avatarUrl: is_string($snippet['authorProfileImageUrl'] ?? null) ? $snippet['authorProfileImageUrl'] : null,
                            profileUrl: is_string($snippet['authorChannelUrl'] ?? null) ? $snippet['authorChannelUrl'] : null,
                        ),
                        fromSelf: $authorId !== '' && $authorId === $channelId,
                        threadExternalId: $threadId,
                        parentExternalId: $id === $threadId ? null : $threadId,
                        postExternalId: $videoId !== '' ? $videoId : null,
                        postUrl: $videoId !== '' ? "https://www.youtube.com/watch?v={$videoId}" : null,
                        url: $videoId !== '' ? "https://www.youtube.com/watch?v={$videoId}&lc={$id}" : null,
                        hidden: ($snippet['moderationStatus'] ?? 'published') === 'heldForReview',
                    );
                }

                $reachedOld = $reachedOld || $newest->lessThan($since);
            }

            $pageToken = is_string($list['nextPageToken'] ?? null) ? $list['nextPageToken'] : null;

            if ($pageToken === null || $reachedOld) {
                break;
            }
        }

        return new InboxPage($items);
    }

    public function inboxReply(ChannelContext $ctx, InboxTarget $to, string $text): InboxSent
    {
        $url = self::API.'/comments?part=snippet';

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($this->accessToken($ctx))
            ->post($url, ['snippet' => ['parentId' => $to->threadExternalId, 'textOriginal' => $text]]));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $id = $response->json('id');

        return new InboxSent(is_string($id) && $id !== '' ? $id : null);
    }

    public function inboxAct(ChannelContext $ctx, InboxTarget $item, InboxAction $action): array
    {
        $id = $item->messageExternalId;

        if ($id === null || in_array($action, [InboxAction::Like, InboxAction::Unlike], true)) {
            throw new NotImplementedYet($this->label(), "the inbox action [{$action->value}]");
        }

        // The channel's own comment is deleted; someone else's can only be moderated.
        $delete = $action === InboxAction::Delete && $item->messageFromSelf;

        $url = $delete
            ? self::API.'/comments?'.http_build_query(['id' => $id])
            : self::API.'/comments/setModerationStatus?'.http_build_query([
                'id' => $id,
                'moderationStatus' => match ($action) {
                    InboxAction::Hide => 'heldForReview',
                    InboxAction::Unhide => 'published',
                    default => 'rejected',
                },
            ]);

        $response = PlatformHttp::send($this->label(), fn () => $delete
            ? $this->http($url)->withToken($this->accessToken($ctx))->delete($url)
            : $this->http($url)->withToken($this->accessToken($ctx))->withBody('', 'application/json')->post($url));

        if ($response->failed() && ! ($delete && $response->status() === 404)) {
            throw $this->failure($response);
        }

        return [];
    }
}
