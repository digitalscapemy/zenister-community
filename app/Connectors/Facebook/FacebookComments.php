<?php

namespace App\Connectors\Facebook;

use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\ChannelContext;

/**
 * The first comment under a Page's own post (App\Flows\Contracts\CommentsOnPosts):
 * `POST /{post-id}/comments` with the Page token, so the Page is the author.
 *
 * To check against a real Page:
 * - the permission: written for `pages_manage_engagement` (asked for with
 *   the inbox scopes); whether `pages_manage_posts` alone is enough;
 * - the ID a comment can hang under for each kind of post: a feed post
 *   (`{page}_{post}`), a single photo (`post_id` of the photo upload) and a
 *   video (the video's ID, which is what the publish step stores);
 * - the longest comment Facebook takes (8,000 characters assumed);
 * - whether a link in the comment is unfurled or held back for review.
 */
trait FacebookComments
{
    private const COMMENT_MAX = 8000;

    public function commentOnPost(string $externalId, string $text, ChannelContext $ctx): string
    {
        $scopes = (array) $ctx->channel->scopes;

        if ($scopes !== [] && ! in_array('pages_manage_engagement', $scopes, true)) {
            throw new PermanentError('This connection may post to the Page but not comment on it. Reconnect the channel and allow everything it asks for.', 'permission_missing');
        }

        if (mb_strlen($text) > self::COMMENT_MAX) {
            throw new InvalidInput('A Facebook comment can be at most '.number_format(self::COMMENT_MAX).' characters.', 'text', 'text_too_long');
        }

        $comment = $this->graphPost($ctx, rawurlencode($externalId).'/comments', ['message' => $text]);
        $id = $comment['id'] ?? null;

        if (! is_string($id) || $id === '') {
            throw new TransientError('Facebook did not confirm the comment. Check the post before trying again.');
        }

        return $id;
    }
}
