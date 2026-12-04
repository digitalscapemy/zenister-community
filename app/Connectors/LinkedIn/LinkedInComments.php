<?php

namespace App\Connectors\LinkedIn;

use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\PlatformHttp;

/**
 * The first comment under the member's or the Page's own post
 * (App\Flows\Contracts\CommentsOnPosts): the Comments API,
 * `POST /rest/socialActions/{post URN}/comments`, with the channel as the
 * actor.
 *
 * To check against a real account:
 * - that the URN the Posts API returns (`urn:li:share:…` or
 *   `urn:li:ugcPost:…`) is accepted both in the path and as `object`
 *   (older documentation asks for the `urn:li:activity:…` there);
 * - the permission: `w_member_social` for a profile and
 *   `w_organization_social` for a Page are assumed to cover comments;
 * - where the new comment's ID comes back (`x-restli-id` header or `id`
 *   in the body);
 * - that the message is plain text here, not the "little text" of posts;
 * - the 1,250 character limit.
 */
trait LinkedInComments
{
    private const COMMENT_MAX = 1250;

    public function commentOnPost(string $externalId, string $text, ChannelContext $ctx): string
    {
        if (mb_strlen($text) > self::COMMENT_MAX) {
            throw new InvalidInput('A LinkedIn comment can be at most '.number_format(self::COMMENT_MAX).' characters.', 'text', 'text_too_long');
        }

        $url = self::API.'/rest/socialActions/'.rawurlencode($externalId).'/comments';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, [
            'actor' => self::author($ctx),
            'object' => $externalId,
            'message' => ['text' => $text],
        ]));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $id = $response->header('x-restli-id') ?: (string) ($response->json('id') ?? $response->json('commentUrn') ?? '');

        if ($id === '') {
            throw new TransientError('LinkedIn accepted the comment but did not say which one it is.');
        }

        return $id;
    }
}
