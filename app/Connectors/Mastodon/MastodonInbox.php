<?php

namespace App\Connectors\Mastodon;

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
 * What people write to a Mastodon account, read from its `mention`
 * notifications. Mastodon reports replies, mentions and private mentions
 * the same way, so they are told apart here:
 *
 *   - visibility `direct`                     a direct message,
 *   - a reply to one of the account's posts   a comment,
 *   - anything else that names the account    a mention.
 *
 * Answering posts a reply with the same visibility, starting with the
 * person's handle (without it they are not notified). Liking favourites
 * the post. Polled: Mastodon's push needs a browser-style subscription.
 */
trait MastodonInbox
{
    public function inboxManifest(): InboxManifest
    {
        $actions = [InboxManifest::REPLY, InboxManifest::LIKE];

        return new InboxManifest(
            kinds: [
                InboxKind::Comment->value => $actions,
                InboxKind::DirectMessage->value => $actions,
                InboxKind::Mention->value => $actions,
            ],
            pollSeconds: 180,
        );
    }

    public function inboxPull(ChannelContext $ctx, InboxKind $kind, CarbonImmutable $since, array $cursor = []): InboxPage
    {
        if (! in_array($kind, [InboxKind::Comment, InboxKind::DirectMessage, InboxKind::Mention], true)) {
            return new InboxPage;
        }

        $url = $this->base($ctx->app).'/api/v1/notifications';
        $sinceId = is_string($cursor['since_id'] ?? null) && $cursor['since_id'] !== '' ? $cursor['since_id'] : null;

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($this->accessToken($ctx))
            ->get($url.'?'.http_build_query(array_filter(['types' => ['mention'], 'limit' => 40, 'since_id' => $sinceId]))));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $ownId = (string) $ctx->meta('account_id', '');
        $items = [];
        $newest = null;

        foreach ((array) $response->json() as $notification) {
            $status = is_array($notification) && is_array($notification['status'] ?? null) ? $notification['status'] : null;
            $id = $status === null ? '' : (string) ($status['id'] ?? '');

            if ($status === null || $id === '') {
                continue;
            }

            // Notifications come newest first; IDs grow with time.
            $notificationId = (string) ($notification['id'] ?? '');
            $newest ??= $notificationId !== '' ? $notificationId : null;

            $visibility = (string) ($status['visibility'] ?? 'public');
            $replyToUs = $ownId !== '' && (string) ($status['in_reply_to_account_id'] ?? '') === $ownId;

            $is = match (true) {
                $visibility === 'direct' => InboxKind::DirectMessage,
                $replyToUs => InboxKind::Comment,
                default => InboxKind::Mention,
            };

            $sentAt = InboxItem::time($status['created_at'] ?? null);

            if ($is !== $kind || $sentAt->lessThan($since)) {
                continue;
            }

            $account = (array) ($status['account'] ?? $notification['account'] ?? []);
            $acct = (string) ($account['acct'] ?? '');
            $parentId = (string) ($status['in_reply_to_id'] ?? '');
            $attachments = [];

            foreach ((array) ($status['media_attachments'] ?? []) as $media) {
                if (is_string($media['url'] ?? null) && $media['url'] !== '') {
                    $attachments[] = ['type' => (string) ($media['type'] ?? 'file'), 'url' => $media['url']];
                }
            }

            $items[] = new InboxItem(
                kind: $kind,
                externalId: $id,
                sentAt: $sentAt,
                body: self::inboxText((string) ($status['content'] ?? '')),
                author: new InboxAuthor(
                    id: ($account['id'] ?? '') !== '' ? (string) $account['id'] : null,
                    name: is_string($account['display_name'] ?? null) && $account['display_name'] !== '' ? $account['display_name'] : ($acct !== '' ? $acct : null),
                    handle: $acct !== '' ? "@{$acct}" : null,
                    avatarUrl: is_string($account['avatar'] ?? null) ? $account['avatar'] : null,
                    profileUrl: is_string($account['url'] ?? null) ? $account['url'] : null,
                ),
                parentExternalId: $parentId !== '' ? $parentId : null,
                attachments: $attachments,
                postExternalId: $kind === InboxKind::Comment && $parentId !== '' ? $parentId : null,
                url: is_string($status['url'] ?? null) ? $status['url'] : null,
                liked: (bool) ($status['favourited'] ?? false),
                meta: ['visibility' => $visibility, 'acct' => $acct],
            );
        }

        $newest ??= $sinceId;

        return new InboxPage($items, $newest === null ? [] : ['since_id' => $newest]);
    }

    public function inboxReply(ChannelContext $ctx, InboxTarget $to, string $text): InboxSent
    {
        $url = $this->base($ctx->app).'/api/v1/statuses';
        $acct = ltrim((string) ($to->messageMeta['acct'] ?? $to->participantHandle ?? ''), '@');
        $visibility = (string) ($to->messageMeta['visibility'] ?? 'public');

        // Without the handle in the text, the person is not told about the answer.
        $status = $acct !== '' && ! str_contains(strtolower($text), '@'.strtolower($acct)) ? "@{$acct} {$text}" : $text;

        $body = array_filter([
            'status' => $status,
            'in_reply_to_id' => $to->messageExternalId ?? $to->threadExternalId,
            'visibility' => in_array($visibility, ['public', 'unlisted', 'private', 'direct'], true) ? $visibility : 'public',
        ]);

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($this->accessToken($ctx))
            // The same reply sent twice within an hour is answered with the first one.
            ->withHeaders(['Idempotency-Key' => hash('sha256', $ctx->channel->id.'|'.json_encode($body))])
            ->post($url, $body));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $id = (string) $response->json('id', '');

        return new InboxSent(
            externalId: $id !== '' ? $id : null,
            url: is_string($response->json('url')) ? $response->json('url') : null,
            meta: ['visibility' => $visibility, 'acct' => $acct],
        );
    }

    public function inboxAct(ChannelContext $ctx, InboxTarget $item, InboxAction $action): array
    {
        $id = $item->messageExternalId;

        if ($id === null || ! in_array($action, [InboxAction::Like, InboxAction::Unlike], true)) {
            throw new NotImplementedYet($this->label(), "the inbox action [{$action->value}]");
        }

        $url = $this->base($ctx->app).'/api/v1/statuses/'.rawurlencode($id).'/'.($action === InboxAction::Like ? 'favourite' : 'unfavourite');

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->withToken($this->accessToken($ctx))->post($url));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return [];
    }

    /**
     * A status is HTML: keep its line breaks, drop the tags.
     */
    private static function inboxText(string $html): string
    {
        $text = preg_replace(['~<br\s*/?>~i', '~</p>\s*<p>~i'], ["\n", "\n\n"], $html) ?? $html;

        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5));
    }
}
