<?php

namespace App\Connectors\Instagram;

use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\OAuth\MetaGraph;
use App\Connectors\Runtime\ChannelContext;

/**
 * The first comment under the account's own post or Reel
 * (App\Flows\Contracts\CommentsOnPosts): `POST /{ig-media-id}/comments`
 * on graph.instagram.com (Instagram Login).
 *
 * To check against a real professional account:
 * - the permission: written for `instagram_business_manage_comments`
 *   (asked for with the inbox scopes);
 * - that `message` travels as a form/JSON field and the answer is `{id}`;
 * - the limits assumed here: 2,200 characters and 30 hashtags, as for a
 *   caption;
 * - a post whose publish could not be confirmed is stored under its
 *   container ID (see `reconcile()`); a comment on that ID is refused by
 *   Instagram, which is reported as it is;
 * - what Instagram answers when comments are switched off on the post.
 */
trait InstagramComments
{
    private const COMMENT_MAX = 2200;

    public function commentOnPost(string $externalId, string $text, ChannelContext $ctx): string
    {
        $scopes = (array) $ctx->channel->scopes;

        if ($scopes !== [] && array_intersect($scopes, ['instagram_business_manage_comments', 'instagram_manage_comments']) === []) {
            throw new PermanentError('This connection may post to Instagram but not comment. Reconnect the channel and allow everything it asks for.', 'permission_missing');
        }

        if (mb_strlen($text) > self::COMMENT_MAX) {
            throw new InvalidInput('An Instagram comment can be at most '.number_format(self::COMMENT_MAX).' characters.', 'text', 'text_too_long');
        }

        if (preg_match_all('/(?<![\p{L}\p{N}_])#[\p{L}\p{N}_]+/u', $text) > self::MAX_HASHTAGS) {
            throw new InvalidInput('Instagram allows at most '.self::MAX_HASHTAGS.' hashtags in a comment.', 'text', 'too_many_hashtags');
        }

        $comment = MetaGraph::post(self::LABEL, $this->url($ctx, rawurlencode($externalId).'/comments'), $this->accessToken($ctx), ['message' => $text]);
        $id = $comment['id'] ?? null;

        if (! is_string($id) || $id === '') {
            throw new TransientError('Instagram did not confirm the comment. Check the post before trying again.');
        }

        return $id;
    }
}
