<?php

namespace App\Connectors\Mastodon;

use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\PlatformHttp;

/**
 * The first comment under the account's own post
 * (App\Flows\Contracts\CommentsOnPosts). On Mastodon a comment is a reply:
 * `POST /api/v1/statuses` with `in_reply_to_id`, exactly as the later
 * parts of a thread are published. The idempotency key is built from the
 * post and the text, so the same comment sent twice is one status.
 *
 * To check against a real server:
 * - that the reply takes the server's default visibility (nothing is sent,
 *   so a reply under an unlisted post may come out public);
 * - the server's own character limit (`max_characters` of the channel);
 * - servers other than Mastodon that speak this API (Pleroma, GoToSocial)
 *   and how long they honour `Idempotency-Key`.
 */
trait MastodonComments
{
    public function commentOnPost(string $externalId, string $text, ChannelContext $ctx): string
    {
        $max = (int) ($ctx->meta('max_characters') ?? self::DEFAULT_MAX_CHARACTERS);

        if ($max > 0 && mb_strlen($text) > $max) {
            throw new InvalidInput('A reply on this Mastodon server can be at most '.number_format($max).' characters.', 'text', 'text_too_long');
        }

        $url = $this->base($ctx->app).'/api/v1/statuses';

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($this->accessToken($ctx))
            ->withHeaders(['Idempotency-Key' => hash('sha256', 'comment|'.$ctx->channel->id.'|'.$externalId.'|'.$text)])
            ->post($url, ['status' => $text, 'in_reply_to_id' => $externalId]));

        if ($response->failed() || $response->json('id') === null) {
            throw $this->failure($response);
        }

        return (string) $response->json('id');
    }
}
