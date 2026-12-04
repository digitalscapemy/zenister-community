<?php

namespace App\Connectors\WordPress;

use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\PlatformHttp;

/**
 * The first comment under the site's own article
 * (App\Flows\Contracts\CommentsOnPosts): `POST /wp/v2/comments` with the
 * application password, so the connected user is the author.
 *
 * To check against a real site:
 * - the error codes for an article that takes no comments
 *   (`rest_comment_closed`, `rest_comment_draft_post`,
 *   `rest_comment_trash_post`) and for the flood check
 *   (`comment_flood`) and a repeated comment (`comment_duplicate`);
 * - whether the comment of a logged-in author is published at once or
 *   held for moderation (the site's discussion settings decide);
 * - that plain text is kept as written (WordPress filters the HTML of
 *   users who may not post unfiltered HTML).
 */
trait WordPressComments
{
    public function commentOnPost(string $externalId, string $text, ChannelContext $ctx): string
    {
        if (! ctype_digit($externalId)) {
            throw new PermanentError('That is not an article of this WordPress site.', 'destination_not_found');
        }

        [$username, $password] = $this->secret($ctx);
        $url = $this->apiRoot($ctx).'/wp/v2/comments';

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)
            ->withBasicAuth($username, $password)
            ->post($url, ['post' => (int) $externalId, 'content' => $text]));

        if ($response->failed() || ! is_numeric($response->json('id'))) {
            throw match ($response->json('code')) {
                'rest_comment_closed', 'rest_comment_draft_post', 'rest_comment_trash_post' => new PermanentError('Comments are closed on this article, so the first comment could not be added.', 'feature_not_available', $response->status()),
                'comment_duplicate' => new PermanentError('WordPress already has this exact comment on the article.', 'duplicate_content', $response->status()),
                default => $this->failure($response),
            };
        }

        return (string) $response->json('id');
    }
}
