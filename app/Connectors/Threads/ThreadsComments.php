<?php

namespace App\Connectors\Threads;

use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\OAuth\MetaGraph;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PlatformHttp;
use Illuminate\Support\Sleep;

/**
 * The first comment under the account's own post
 * (App\Flows\Contracts\CommentsOnPosts). On Threads a comment is a reply:
 * a text container with `reply_to_id`, then `threads_publish`, exactly as
 * the later parts of a thread are published.
 *
 * Also the one way a reply is published, here and from the inbox
 * (ThreadsInbox::inboxReply): see publishReply().
 *
 * To check against a real account:
 * - whether `threads_content_publish` is enough to reply to one's own
 *   post, or `threads_manage_replies` is needed too (both are asked for);
 * - the 500 character limit for a reply.
 */
trait ThreadsComments
{
    private const COMMENT_MAX = 500;

    /** Seconds between looks at a reply container that is not ready, about 30 seconds in all (what Meta advises). */
    private const REPLY_WAITS = [1, 2, 3, 4, 5, 5, 5, 5];

    /** Seconds before publishing again when Threads could not find a container it had just made. */
    private const REPLY_PUBLISH_RETRIES = [3, 6];

    public function commentOnPost(string $externalId, string $text, ChannelContext $ctx): string
    {
        if (mb_strlen($text) > self::COMMENT_MAX) {
            throw new InvalidInput('A Threads reply can be at most '.self::COMMENT_MAX.' characters.', 'text', 'text_too_long');
        }

        return $this->publishReply($ctx, $externalId, $text);
    }

    /**
     * Publish a text reply and return its ID.
     *
     * Threads makes the container in the background: published at once it
     * is often "not found" (error 24 / 4279009) and nothing goes out. So the
     * container is looked at until it is FINISHED, then published. A publish
     * that still fails is tried again only while the container says it was
     * not published, so a reply never goes out twice.
     */
    private function publishReply(ChannelContext $ctx, string $replyToId, string $text): string
    {
        $container = $this->createContainer($ctx, ['media_type' => 'TEXT', 'text' => $text, 'reply_to_id' => $replyToId]);

        $this->waitForReplyContainer($ctx, $container);

        $retries = self::REPLY_PUBLISH_RETRIES;

        while (true) {
            try {
                $published = MetaGraph::post(self::LABEL, $this->url($ctx, "{$ctx->channel->external_id}/threads_publish"), $this->accessToken($ctx), [
                    'creation_id' => $container,
                ]);
            } catch (TransientError $e) {
                if ($retries === [] || $this->replyContainerStatus($ctx, $container) === 'PUBLISHED') {
                    throw $e;
                }

                Sleep::for(array_shift($retries))->seconds();

                continue;
            }

            $id = (string) ($published['id'] ?? '');

            if ($id === '') {
                throw new TransientError('Threads did not confirm the reply. Look on Threads before sending it again.');
            }

            return $id;
        }
    }

    private function waitForReplyContainer(ChannelContext $ctx, string $container): void
    {
        foreach ([0, ...self::REPLY_WAITS] as $wait) {
            if ($wait > 0) {
                Sleep::for($wait)->seconds();
            }

            $status = $this->replyContainerStatus($ctx, $container, $error);

            if ($status === 'FINISHED') {
                return;
            }

            if ($status === 'ERROR') {
                throw new PermanentError('Threads could not prepare the reply'.($error !== null ? ' ('.PlatformHttp::clip(strtolower(str_replace('_', ' ', $error))).')' : '').'.', 'platform_rejected');
            }

            if (in_array($status, ['EXPIRED', 'PUBLISHED'], true)) {
                break;
            }
        }

        // Still not ready: publishing is tried anyway, and retried if Threads cannot find it yet.
    }

    /**
     * The container's status, or '' when Threads cannot say (yet).
     */
    private function replyContainerStatus(ChannelContext $ctx, string $container, ?string &$error = null): string
    {
        try {
            $answer = MetaGraph::get(self::LABEL, $this->url($ctx, $container), $this->accessToken($ctx), ['fields' => 'status,error_message']);
        } catch (ConnectorException) {
            // A container Threads has only just made can be "not found" for a moment.
            return '';
        }

        $error = is_string($answer['error_message'] ?? null) && $answer['error_message'] !== '' ? $answer['error_message'] : null;

        return (string) ($answer['status'] ?? '');
    }
}
