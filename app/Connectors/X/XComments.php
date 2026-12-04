<?php

namespace App\Connectors\X;

use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\PlatformHttp;

/**
 * The first comment under the account's own post
 * (App\Flows\Contracts\CommentsOnPosts). On X a comment is a reply:
 * `POST /2/tweets` with `reply.in_reply_to_tweet_id`, exactly as the later
 * parts of a thread are published.
 *
 * To check against a real account:
 * - that the app's API tier allows the write (it counts against the same
 *   posting limits as a post);
 * - the length: X counts weighted characters and the account's own limit
 *   (Premium) applies; nothing is counted here, X's refusal is passed on;
 * - a reply with the same text as an earlier one is refused as a
 *   duplicate.
 */
trait XComments
{
    public function commentOnPost(string $externalId, string $text, ChannelContext $ctx): string
    {
        if (! preg_match('/^\d{1,25}$/', $externalId)) {
            throw new PermanentError('That is not an X post.', 'destination_not_found');
        }

        if (trim($text) === '') {
            throw new InvalidInput('A reply on X needs text.', 'text', 'text_required');
        }

        $url = self::API.'/tweets';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, [
            'text' => $text,
            'reply' => ['in_reply_to_tweet_id' => $externalId],
        ]));

        $id = $response->json('data.id');

        if ($response->failed() || ! is_string($id) || $id === '') {
            throw $this->failure($response);
        }

        return $id;
    }
}
