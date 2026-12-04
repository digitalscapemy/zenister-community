<?php

namespace App\Connectors\YouTube;

use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\PlatformHttp;

/**
 * The first comment under the channel's own video
 * (App\Flows\Contracts\CommentsOnPosts): `commentThreads.insert` of the
 * Data API, as the channel.
 *
 * To check against a real channel:
 * - the scope: `youtube.force-ssl` (asked for with the inbox scopes);
 *   `youtube.upload` alone cannot comment;
 * - the quota cost (50 units per insert at the time of writing);
 * - the reasons YouTube gives when a comment cannot be placed:
 *   `commentsDisabled` (also every "made for kids" video), `forbidden`
 *   and `videoNotFound` for a video that is still private or processing;
 * - whether `snippet.channelId` is still required next to `videoId`;
 * - the 10,000 character limit;
 * - pinning the comment is not possible through the API.
 */
trait YouTubeComments
{
    private const COMMENT_MAX = 10000;

    public function commentOnPost(string $externalId, string $text, ChannelContext $ctx): string
    {
        $scopes = (array) $ctx->channel->scopes;

        if ($scopes !== [] && array_intersect($scopes, ['https://www.googleapis.com/auth/youtube.force-ssl', 'https://www.googleapis.com/auth/youtubepartner']) === []) {
            throw new PermanentError('This connection may upload videos but not comment on them. Reconnect the channel with the inbox permission.', 'permission_missing');
        }

        if (mb_strlen($text) > self::COMMENT_MAX) {
            throw new InvalidInput('A YouTube comment can be at most '.number_format(self::COMMENT_MAX).' characters.', 'text', 'text_too_long');
        }

        $url = self::API.'/commentThreads?part=snippet';

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($this->accessToken($ctx))
            ->post($url, ['snippet' => [
                'channelId' => $ctx->channel->external_id,
                'videoId' => $externalId,
                'topLevelComment' => ['snippet' => ['textOriginal' => $text]],
            ]]));

        if ($response->failed()) {
            $reason = (string) ($response->json('error.errors.0.reason') ?? '');

            throw match ($reason) {
                'commentsDisabled' => new PermanentError('Comments are switched off for this video (they always are on videos made for kids), so the first comment could not be added.', 'feature_not_available', $response->status()),
                'videoNotFound' => new PermanentError('YouTube could not find the video to comment on. A private video, or one that is still being processed, cannot take comments.', 'destination_not_found', $response->status()),
                default => $this->failure($response),
            };
        }

        $id = $response->json('id');

        if (! is_string($id) || $id === '') {
            throw new TransientError('YouTube did not confirm the comment. Check the video before trying again.');
        }

        return $id;
    }
}
