<?php

namespace App\Connectors\X;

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
 * What people write to an X account (API v2):
 *
 *   - comments   replies to the account's posts,
 *   - mentions   other posts that name the account,
 *   - messages   direct messages (`/2/dm_events`).
 *
 * Replies and mentions come from one timeline (`/2/users/{id}/mentions`)
 * and are told apart by whom the post answers. Answering posts a reply;
 * liking and hiding use the like and hidden-reply endpoints (X only lets
 * the author of a conversation hide replies in it). A direct message is
 * answered in its conversation.
 *
 * Polled. Every call counts against the API plan of Zenister's X app, so
 * the pulls are far apart; a plan that does not include an endpoint
 * answers 403 or 402, which is recorded on the channel's sync state and
 * shown as "not available" rather than breaking anything else.
 *
 * To check against a real account before this is relied on:
 *   - which API tier allows `/users/{id}/mentions`, `/dm_events` and
 *     `/dm_conversations/.../messages` (reading mentions needs Basic or
 *     pay-per-use; direct messages may need more),
 *   - that the OAuth 2.0 scopes `dm.read`, `dm.write` and
 *     `tweet.moderate.write` can be asked for by the app without changing
 *     its settings, and what X answers when they are not granted,
 *   - the shape of `includes.users` / `includes.media` with the
 *     expansions used here, and `attachments.media_keys` on a DM event,
 *   - whether `since_id` and `start_time` may be sent together,
 *   - the ID of a one-to-one conversation (`{lower id}-{higher id}`), used
 *     to find the other person when the newest message is the account's own.
 */
trait XInbox
{
    public function inboxManifest(): InboxManifest
    {
        $public = ['tweet.read', 'users.read', 'tweet.write'];

        return new InboxManifest(
            kinds: [
                InboxKind::Comment->value => [InboxManifest::REPLY, InboxManifest::LIKE, InboxManifest::HIDE],
                InboxKind::Mention->value => [InboxManifest::REPLY, InboxManifest::LIKE],
                InboxKind::DirectMessage->value => [InboxManifest::REPLY],
            ],
            pollSeconds: 900,
            scopes: [
                InboxKind::Comment->value => $public,
                InboxKind::Mention->value => $public,
                InboxKind::DirectMessage->value => ['dm.read', 'dm.write'],
            ],
            replyMax: [
                InboxKind::Comment->value => self::MAX_WEIGHTED,
                InboxKind::Mention->value => self::MAX_WEIGHTED,
                InboxKind::DirectMessage->value => 10000,
            ],
        );
    }

    public function inboxPull(ChannelContext $ctx, InboxKind $kind, CarbonImmutable $since, array $cursor = []): InboxPage
    {
        return match ($kind) {
            InboxKind::Comment, InboxKind::Mention => $this->inboxMentions($ctx, $kind, $since, $cursor),
            InboxKind::DirectMessage => $this->inboxMessages($ctx, $since),
            default => new InboxPage,
        };
    }

    public function inboxReply(ChannelContext $ctx, InboxTarget $to, string $text): InboxSent
    {
        if ($to->kind === InboxKind::DirectMessage) {
            $url = self::API.'/dm_conversations/'.rawurlencode($to->threadExternalId).'/messages';

            $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, ['text' => $text]));

            if ($response->failed()) {
                throw $this->failure($response);
            }

            $id = (string) $response->json('data.dm_event_id', '');

            return new InboxSent($id !== '' ? $id : null);
        }

        $replyTo = $to->messageExternalId ?? $to->threadExternalId;

        if (preg_match('/^\d{1,25}$/', $replyTo) !== 1) {
            throw new PermanentError('That is not an X post.', 'destination_not_found');
        }

        $url = self::API.'/tweets';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, [
            'text' => $text,
            'reply' => ['in_reply_to_tweet_id' => $replyTo],
        ]));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $id = (string) $response->json('data.id', '');
        $handle = ltrim((string) $ctx->channel->handle, '@');

        return new InboxSent(
            $id !== '' ? $id : null,
            $id !== '' ? 'https://x.com/'.($handle !== '' ? $handle : 'i/web').'/status/'.$id : null,
        );
    }

    public function inboxAct(ChannelContext $ctx, InboxTarget $item, InboxAction $action): array
    {
        $id = $item->messageExternalId;

        if ($id === null || preg_match('/^\d{1,25}$/', $id) !== 1 || $item->kind === InboxKind::DirectMessage || $action === InboxAction::Delete) {
            throw new NotImplementedYet($this->label(), "the inbox action [{$action->value}]");
        }

        $me = rawurlencode((string) $ctx->channel->external_id);

        $response = PlatformHttp::send($this->label(), fn () => match ($action) {
            InboxAction::Like => $this->api(self::API."/users/{$me}/likes", $ctx)->post(self::API."/users/{$me}/likes", ['tweet_id' => $id]),
            InboxAction::Unlike => $this->api(self::API."/users/{$me}/likes/{$id}", $ctx)->delete(self::API."/users/{$me}/likes/{$id}"),
            default => $this->api(self::API."/tweets/{$id}/hidden", $ctx)->put(self::API."/tweets/{$id}/hidden", ['hidden' => $action === InboxAction::Hide]),
        });

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return [];
    }

    /**
     * The mentions timeline, split: an answer to the account is a comment,
     * anything else that names it is a mention.
     *
     * @param  array<string, mixed>  $cursor
     */
    private function inboxMentions(ChannelContext $ctx, InboxKind $kind, CarbonImmutable $since, array $cursor): InboxPage
    {
        $me = (string) $ctx->channel->external_id;
        $url = self::API.'/users/'.rawurlencode($me).'/mentions';
        $sinceId = is_string($cursor['since_id'] ?? null) && preg_match('/^\d{1,25}$/', $cursor['since_id']) === 1 ? $cursor['since_id'] : null;

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->get($url, array_filter([
            'max_results' => 100,
            // One or the other: the ID is exact, the time is for the first pull.
            'since_id' => $sinceId,
            'start_time' => $sinceId === null ? $since->utc()->format('Y-m-d\TH:i:s\Z') : null,
            'tweet.fields' => 'created_at,conversation_id,in_reply_to_user_id,referenced_tweets,author_id,attachments',
            'expansions' => 'author_id,attachments.media_keys',
            'user.fields' => 'name,username,profile_image_url',
            'media.fields' => 'type,url,preview_image_url',
        ])));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $users = self::inboxIndex($response->json('includes.users'), 'id');
        $media = self::inboxIndex($response->json('includes.media'), 'media_key');
        $items = [];
        $newest = $sinceId;

        foreach ((array) $response->json('data', []) as $post) {
            $id = is_array($post) ? (string) ($post['id'] ?? '') : '';

            if (! is_array($post) || $id === '') {
                continue;
            }

            // IDs grow with time, and are too long for an integer on some systems: compare as text of equal length.
            if ($newest === null || strlen($id) > strlen($newest) || (strlen($id) === strlen($newest) && strcmp($id, $newest) > 0)) {
                $newest = $id;
            }

            $authorId = (string) ($post['author_id'] ?? '');
            $is = (string) ($post['in_reply_to_user_id'] ?? '') === $me ? InboxKind::Comment : InboxKind::Mention;

            if ($is !== $kind || $authorId === $me) {
                continue;
            }

            $parent = null;

            foreach ((array) ($post['referenced_tweets'] ?? []) as $reference) {
                if (($reference['type'] ?? null) === 'replied_to' && is_string($reference['id'] ?? null)) {
                    $parent = $reference['id'];
                }
            }

            $conversation = (string) ($post['conversation_id'] ?? '');
            $author = self::inboxPerson($users[$authorId] ?? ['id' => $authorId]);
            $username = ltrim((string) $author->handle, '@');

            $items[] = new InboxItem(
                kind: $kind,
                externalId: $id,
                sentAt: InboxItem::time($post['created_at'] ?? null),
                body: (string) ($post['text'] ?? ''),
                author: $author,
                // A reply joins the conversation its parent is in, when that is known; otherwise it starts one.
                parentExternalId: $kind === InboxKind::Comment ? $parent : null,
                attachments: self::inboxMedia((array) ($post['attachments']['media_keys'] ?? []), $media),
                postExternalId: $kind === InboxKind::Comment && $conversation !== '' ? $conversation : null,
                postUrl: $kind === InboxKind::Comment && $conversation !== '' ? "https://x.com/i/web/status/{$conversation}" : null,
                url: 'https://x.com/'.($username !== '' ? $username : 'i/web').'/status/'.$id,
            );
        }

        return new InboxPage($items, $newest === null ? [] : ['since_id' => $newest]);
    }

    /**
     * Direct messages of the last 30 days, newest first. A conversation is
     * named after the other person; a group is named after whoever wrote.
     */
    private function inboxMessages(ChannelContext $ctx, CarbonImmutable $since): InboxPage
    {
        $me = (string) $ctx->channel->external_id;
        $url = self::API.'/dm_events';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->get($url, [
            'max_results' => 100,
            'event_types' => 'MessageCreate',
            'dm_event.fields' => 'id,text,created_at,sender_id,dm_conversation_id,participant_ids,attachments',
            'expansions' => 'sender_id,participant_ids,attachments.media_keys',
            'user.fields' => 'name,username,profile_image_url',
            'media.fields' => 'type,url,preview_image_url',
        ]));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $users = self::inboxIndex($response->json('includes.users'), 'id');
        $media = self::inboxIndex($response->json('includes.media'), 'media_key');
        $items = [];

        foreach ((array) $response->json('data', []) as $event) {
            $id = is_array($event) ? (string) ($event['id'] ?? '') : '';
            $conversation = is_array($event) ? (string) ($event['dm_conversation_id'] ?? '') : '';
            $sentAt = is_array($event) ? InboxItem::time($event['created_at'] ?? null) : null;

            if (! is_array($event) || $sentAt === null || $id === '' || $conversation === '' || $sentAt->lessThan($since)) {
                continue;
            }

            $senderId = (string) ($event['sender_id'] ?? '');
            $fromSelf = $senderId === $me;

            // The other side: named in the event, else read from a one-to-one conversation's ID.
            $others = array_values(array_filter(
                array_map('strval', [...(array) ($event['participant_ids'] ?? []), ...explode('-', $conversation)]),
                fn (string $participant) => $participant !== $me && ctype_digit($participant),
            ));
            $otherId = $fromSelf ? ($others[0] ?? null) : $senderId;

            $items[] = new InboxItem(
                kind: InboxKind::DirectMessage,
                externalId: $id,
                sentAt: $sentAt,
                body: (string) ($event['text'] ?? ''),
                author: $fromSelf ? null : self::inboxPerson($users[$senderId] ?? ['id' => $senderId]),
                fromSelf: $fromSelf,
                threadExternalId: $conversation,
                participant: $otherId === null ? null : self::inboxPerson($users[$otherId] ?? ['id' => $otherId]),
                attachments: self::inboxMedia((array) ($event['attachments']['media_keys'] ?? []), $media),
            );
        }

        return new InboxPage($items);
    }

    /**
     * @param  array<string, mixed>  $user
     */
    private static function inboxPerson(array $user): InboxAuthor
    {
        $username = (string) ($user['username'] ?? '');

        return new InboxAuthor(
            id: ($user['id'] ?? '') !== '' ? (string) $user['id'] : null,
            name: is_string($user['name'] ?? null) && $user['name'] !== '' ? $user['name'] : ($username !== '' ? $username : null),
            handle: $username !== '' ? "@{$username}" : null,
            avatarUrl: is_string($user['profile_image_url'] ?? null) ? $user['profile_image_url'] : null,
            profileUrl: $username !== '' ? "https://x.com/{$username}" : null,
        );
    }

    /**
     * @param  array<int, mixed>  $keys
     * @param  array<string, array<string, mixed>>  $media
     * @return list<array{type: string, url: string}>
     */
    private static function inboxMedia(array $keys, array $media): array
    {
        $attachments = [];

        foreach ($keys as $key) {
            $file = is_string($key) ? ($media[$key] ?? null) : null;

            // A photo has its own address; of a video or a GIF the API only gives a still, which is shown as a picture.
            $url = $file['url'] ?? $file['preview_image_url'] ?? null;

            if (is_string($url) && $url !== '') {
                $attachments[] = ['type' => 'image', 'url' => $url];
            }
        }

        return $attachments;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function inboxIndex(mixed $rows, string $key): array
    {
        $index = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && isset($row[$key])) {
                $index[(string) $row[$key]] = $row;
            }
        }

        return $index;
    }
}
