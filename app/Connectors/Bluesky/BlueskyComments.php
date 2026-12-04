<?php

namespace App\Connectors\Bluesky;

use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\PlatformHttp;
use Carbon\CarbonImmutable;

/**
 * The first comment under the account's own post
 * (App\Flows\Contracts\CommentsOnPosts). On Bluesky a comment is a reply:
 * a post record whose `reply` names the post as root and parent, each by
 * URI and CID. Only the URI is stored with the target, so the CID is read
 * back from the account's own server first (`com.atproto.repo.getRecord`).
 *
 * To check against a real account:
 * - that `getRecord` on the account's PDS answers `{uri, cid, value}` for
 *   a post that was just written;
 * - that links in the reply become clickable with the same facets as in a
 *   post;
 * - the 300 character limit (graphemes; characters are counted here).
 */
trait BlueskyComments
{
    private const COMMENT_MAX = 300;

    public function commentOnPost(string $externalId, string $text, ChannelContext $ctx): string
    {
        if (mb_strlen($text) > self::COMMENT_MAX) {
            throw new InvalidInput('A Bluesky reply can be at most '.self::COMMENT_MAX.' characters.', 'text', 'text_too_long');
        }

        $service = $this->service($ctx);
        $token = $this->accessToken($ctx);
        $lookup = $service.'/xrpc/com.atproto.repo.getRecord';

        $post = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($lookup)
            ->withToken($token)
            ->get($lookup, [
                'repo' => $ctx->channel->external_id,
                'collection' => 'app.bsky.feed.post',
                'rkey' => self::rkey($externalId),
            ]));

        if ($post->failed()) {
            throw $post->json('error') === 'RecordNotFound'
                ? new PermanentError('The post is not on Bluesky any more, so the reply could not be added.', 'destination_not_found', $post->status())
                : $this->failure($post);
        }

        $uri = $post->json('uri');
        $cid = $post->json('cid');

        if (! is_string($uri) || ! is_string($cid) || $cid === '') {
            throw new PermanentError('Bluesky did not say which post to reply to.', 'destination_not_found');
        }

        // A post that is itself a reply keeps its thread's root.
        $root = $post->json('value.reply.root');
        $parent = ['uri' => $uri, 'cid' => $cid];

        $record = [
            '$type' => 'app.bsky.feed.post',
            'text' => $text,
            'createdAt' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'reply' => [
                'root' => is_array($root) && isset($root['uri'], $root['cid']) ? ['uri' => $root['uri'], 'cid' => $root['cid']] : $parent,
                'parent' => $parent,
            ],
        ];

        if (($facets = self::linkFacets($text)) !== []) {
            $record['facets'] = $facets;
        }

        $url = $service.'/xrpc/com.atproto.repo.createRecord';

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)
            ->withToken($token)
            ->post($url, [
                'repo' => $ctx->channel->external_id,
                'collection' => 'app.bsky.feed.post',
                'record' => $record,
            ]));

        if ($response->failed() || ! is_string($response->json('uri'))) {
            throw $this->failure($response);
        }

        return $response->json('uri');
    }
}
