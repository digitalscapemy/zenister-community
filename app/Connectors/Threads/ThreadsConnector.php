<?php

namespace App\Connectors\Threads;

use App\Connectors\Contracts\InboxSource;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RestartPlan;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Manifest\PostType;
use App\Connectors\OAuth\MetaGraph;
use App\Connectors\OAuth\OAuth2Connector;
use App\Connectors\OAuth\SwapsForLongLivedToken;
use App\Connectors\Runtime\AppCredentials;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PlatformHttp;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepPlan;
use App\Connectors\Runtime\StepResult;
use App\Flows\Contracts\CommentsOnPosts;
use Carbon\CarbonImmutable;

/**
 * Threads accounts (Threads API): connect, long-lived token and its
 * refresh, profile and health.
 *
 * Publishes today: text, one image or video, a carousel of 2 to 20, and
 * threads (every further part is a reply to the part before it). Each part
 * is a container, a wait until Threads has prepared it, and a publish call.
 * Deleting works when the app has the `threads_delete` permission.
 *
 * The first comment is in ThreadsComments. Not built: topic tags, GIFs, polls.
 */
final class ThreadsConnector extends OAuth2Connector implements CommentsOnPosts, InboxSource, Publisher
{
    use SwapsForLongLivedToken;

    /** The first comment under a published post (CommentsOnPosts). */
    use ThreadsComments;

    /** Inbox (InboxSource): replies under the account's posts, and mentions. */
    use ThreadsInbox;

    public const DEFAULT_API_VERSION = 'v1.0';

    private const LABEL = 'Threads';

    private const TEXT_MAX = 500;

    private const MAX_CAROUSEL = 20;

    private const MAX_LINKS = 5;

    private const MAX_IMAGE_BYTES = 8 * 1024 * 1024;

    private const MAX_VIDEO_BYTES = 1024 * 1024 * 1024;

    private const MAX_VIDEO_MS = 300_000;

    private const IMAGE_TYPES = ['image/jpeg', 'image/png'];

    private const VIDEO_TYPES = ['video/mp4', 'video/quicktime'];

    private const REPLY_CONTROLS = ['everyone', 'accounts_you_follow', 'mentioned_only', 'parent_post_author_only', 'followers_only'];

    protected string $clientIdField = 'app_id';

    protected string $clientSecretField = 'app_secret';

    protected string $scopeSeparator = ',';

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->definition(),
            postTypes: [
                new PostType('feed', 'Post', textMax: self::TEXT_MAX, mediaMax: self::MAX_CAROUSEL),
            ],
            features: ['firstComment' => true, 'thread' => true, 'deletePost' => true, 'nativeIdempotency' => false],
            inbox: $this->inboxManifest(),
        );
    }

    protected function platform(): string
    {
        return 'threads';
    }

    protected function authorizeUrl(AppCredentials $app): string
    {
        return 'https://threads.com/oauth/authorize';
    }

    protected function tokenUrl(AppCredentials $app): string
    {
        return $this->graphHost().'/oauth/access_token';
    }

    protected function graphHost(): string
    {
        return 'https://graph.threads.net';
    }

    protected function grantPrefix(): string
    {
        return 'th';
    }

    protected function profile(string $accessToken, AppCredentials $app): ChannelProfile
    {
        $me = MetaGraph::get(
            self::LABEL,
            $this->graphHost().'/'.self::version($app).'/me',
            $accessToken,
            ['fields' => 'id,username,name,threads_profile_picture_url'],
        );

        $username = (string) ($me['username'] ?? '');

        return new ChannelProfile(
            externalId: (string) ($me['id'] ?? ''),
            name: (string) ($me['name'] ?? '') ?: $username,
            handle: $username !== '' ? "@{$username}" : null,
            avatarUrl: $me['threads_profile_picture_url'] ?? null,
            profileUrl: $username !== '' ? "https://www.threads.com/@{$username}" : null,
        );
    }

    public function health(ChannelContext $ctx): ChannelProfile
    {
        try {
            return $this->profile($this->accessToken($ctx), $ctx->app);
        } catch (ConnectorException $e) {
            throw MetaGraph::asHealth(self::LABEL, $e);
        }
    }

    public function channelLimits(ChannelContext $ctx): array
    {
        return [];
    }

    public function plan(PublishRequest $request): StepPlan
    {
        if ($request->postType !== 'feed') {
            throw new NotImplementedYet(self::LABEL, "publishing a {$request->postType}");
        }

        $steps = [];

        foreach (self::parts($request) as $part => $content) {
            self::assertPublishable($content, $part);

            if (count($content['media']) > 1) {
                foreach (array_keys($content['media']) as $position) {
                    // A second container for the same file is simply never used.
                    $steps[] = new Step(self::key($part, "media:{$position}:container"), repeatable: true, payload: ['part' => $part, 'media' => $position]);
                }

                $steps[] = new Step(self::key($part, 'children:ready'), repeatable: true, payload: ['part' => $part]);
            }

            $steps[] = new Step(self::key($part, 'container'), repeatable: true, payload: ['part' => $part]);
            $steps[] = new Step(self::key($part, 'container:ready'), repeatable: true, payload: ['part' => $part]);
            // Publishing is what posts; an unanswered call is asked about, never repeated blindly.
            $steps[] = new Step(self::key($part, 'publish'), repeatable: false, payload: ['part' => $part]);
        }

        return new StepPlan(...$steps);
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $parts = self::parts($request);
        $part = (int) ($step->payload['part'] ?? 0);
        $content = $parts[$part] ?? throw new NotImplementedYet(self::LABEL, "the publishing step [{$step->key}]");
        $media = $content['media'];

        if (isset($step->payload['media'])) {
            $file = $media[(int) $step->payload['media']] ?? throw new NotImplementedYet(self::LABEL, "the publishing step [{$step->key}]");

            return StepResult::done(['id' => $this->createContainer($ctx, [...self::mediaFields($file), 'is_carousel_item' => true])]);
        }

        switch ($step->key) {
            case self::key($part, 'children:ready'):
                $slowest = null;

                foreach (array_keys($media) as $position) {
                    $wait = $this->containerWait($ctx, self::stepId($done, self::key($part, "media:{$position}:container")), $media[$position]->isVideo(), self::key($part, 'media:0:container'));
                    $slowest = $wait === null ? $slowest : max($slowest ?? 0, $wait);
                }

                return $slowest === null ? StepResult::done() : StepResult::wait($slowest);

            case self::key($part, 'container'):
                $body = match (true) {
                    $media === [] => ['media_type' => 'TEXT', 'link_attachment' => $part === 0 ? self::linkAttachment($request) : null],
                    count($media) === 1 => self::mediaFields($media[0]),
                    default => [
                        'media_type' => 'CAROUSEL',
                        'children' => implode(',', array_map(fn (int $position) => self::stepId($done, self::key($part, "media:{$position}:container")), array_keys($media))),
                    ],
                };

                $body['text'] = $content['text'];
                $body['reply_control'] = self::replyControl($request);

                // A thread: every part replies to the one before it.
                if ($part > 0) {
                    $body['reply_to_id'] = self::stepId($done, self::key($part - 1, 'publish'), 'The earlier part of this thread was not published. Try again.');
                }

                return StepResult::done(['id' => $this->createContainer($ctx, $body)]);

            case self::key($part, 'container:ready'):
                $video = (bool) array_filter($media, fn (PublishMedia $file) => $file->isVideo());
                $wait = $this->containerWait($ctx, self::stepId($done, self::key($part, 'container')), $video, self::key($part, count($media) > 1 ? 'media:0:container' : 'container'));

                return $wait === null ? StepResult::done() : StepResult::wait($wait);

            case self::key($part, 'publish'):
                $published = MetaGraph::post(self::LABEL, $this->url($ctx, "{$ctx->channel->external_id}/threads_publish"), $this->accessToken($ctx), [
                    'creation_id' => self::stepId($done, self::key($part, 'container')),
                ]);

                $id = (string) ($published['id'] ?? '');

                if ($id === '') {
                    // Answered without an ID: the container's status will say whether it went out.
                    throw new TransientError('Threads did not confirm the post. It will be checked again.');
                }

                return $this->publishResult($part, count($parts), $id, $ctx, $done);
        }

        throw new NotImplementedYet(self::LABEL, "the publishing step [{$step->key}]");
    }

    /**
     * Did a publish that was started and never answered happen? The
     * container knows: PUBLISHED means it went out, FINISHED or IN_PROGRESS
     * that it certainly did not.
     *
     * A published container does not name the post it became. The post is
     * looked up among the account's newest posts (or replies) by text and
     * time. When it cannot be found, the last part can still be closed with
     * the container's ID standing in (nothing replies to it); for any other
     * part nobody can tell what to reply to, so the answer is "cannot tell".
     */
    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        $parts = self::parts($request);
        $part = (int) ($step->payload['part'] ?? 0);
        $startedAt = $step->payload['started_at'] ?? null;
        $containerId = $done->get(self::key($part, 'container'))['id'] ?? null;

        if (! isset($parts[$part]) || $step->key !== self::key($part, 'publish') || ! is_string($containerId) || ! is_string($startedAt)) {
            return null;
        }

        $status = (string) (MetaGraph::get(self::LABEL, $this->url($ctx, $containerId), $this->accessToken($ctx), ['fields' => 'status'])['status'] ?? '');

        if (in_array($status, ['FINISHED', 'IN_PROGRESS'], true)) {
            return StepResult::absent();
        }

        if ($status !== 'PUBLISHED') {
            return null;
        }

        $id = $this->findPublished($ctx, $part > 0 ? 'replies' : 'threads', $parts[$part]['text'], CarbonImmutable::parse($startedAt)->subMinutes(2));

        if ($id !== null) {
            return $this->publishResult($part, count($parts), $id, $ctx, $done);
        }

        if ($part === count($parts) - 1) {
            return $this->publishResult($part, count($parts), $containerId, $ctx, $done);
        }

        return null;
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        MetaGraph::delete(self::LABEL, $this->url($ctx, $externalId), $this->accessToken($ctx));
    }

    public function resources(string $kind, ChannelContext $ctx, array $params = []): array
    {
        return [];
    }

    /**
     * The post and the follow-up parts of its thread, in order.
     *
     * @return list<array{text: string, media: list<PublishMedia>}>
     */
    private static function parts(PublishRequest $request): array
    {
        $parts = [['text' => $request->text, 'media' => $request->media]];

        foreach ((array) ($request->options['chain'] ?? []) as $part) {
            $parts[] = [
                'text' => (string) ($part['text'] ?? ''),
                'media' => array_values(array_filter((array) ($part['media'] ?? []), fn ($media) => $media instanceof PublishMedia)),
            ];
        }

        return $parts;
    }

    /**
     * Step keys of the first post are plain; those of a later part carry its number.
     */
    private static function key(int $part, string $name): string
    {
        return $part === 0 ? $name : "thread:{$part}:{$name}";
    }

    /**
     * What Threads takes, said while planning so it is caught before scheduling.
     *
     * @param  array{text: string, media: list<PublishMedia>}  $content
     */
    private static function assertPublishable(array $content, int $part): void
    {
        $textField = $part === 0 ? 'text' : 'chain.'.($part - 1).'.text';
        $mediaField = $part === 0 ? 'media' : 'chain.'.($part - 1).'.media';

        if ($content['media'] === [] && trim($content['text']) === '') {
            throw new InvalidInput('A Threads post needs text, an image or a video.', $textField, 'text_required');
        }

        if (count($content['media']) > self::MAX_CAROUSEL) {
            throw new InvalidInput('Threads allows at most '.self::MAX_CAROUSEL.' images and videos per post.', $mediaField, 'too_many_media');
        }

        if (preg_match_all('~https?://[^\s<>"\')\]]+~u', $content['text'], $links) && count(array_unique($links[0])) > self::MAX_LINKS) {
            throw new InvalidInput('Threads allows at most '.self::MAX_LINKS.' links in a post.', $textField, 'too_many_links');
        }

        foreach ($content['media'] as $file) {
            if ($file->isVideo()) {
                if (! in_array($file->mimeType, self::VIDEO_TYPES, true)) {
                    throw new InvalidInput('Threads accepts MP4 and MOV videos.', $mediaField, 'media_type_not_supported');
                }

                if ($file->sizeBytes !== null && $file->sizeBytes > self::MAX_VIDEO_BYTES) {
                    throw new InvalidInput('Threads accepts videos up to 1 GB.', $mediaField, 'media_too_large');
                }

                if ($file->durationMs !== null && $file->durationMs > self::MAX_VIDEO_MS) {
                    throw new InvalidInput('Threads accepts videos up to 5 minutes long.', $mediaField, 'media_duration');
                }

                continue;
            }

            if (! in_array($file->mimeType, self::IMAGE_TYPES, true)) {
                throw new InvalidInput('Threads accepts JPEG and PNG images.', $mediaField, 'media_type_not_supported');
            }

            if ($file->sizeBytes !== null && $file->sizeBytes > self::MAX_IMAGE_BYTES) {
                throw new InvalidInput('Threads accepts images up to 8 MB. Use a smaller image.', $mediaField, 'media_too_large');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function mediaFields(PublishMedia $file): array
    {
        return $file->isVideo()
            ? ['media_type' => 'VIDEO', 'video_url' => $file->url, 'alt_text' => $file->altText]
            : ['media_type' => 'IMAGE', 'image_url' => $file->url, 'alt_text' => $file->altText];
    }

    private static function replyControl(PublishRequest $request): ?string
    {
        $control = $request->options['reply_control'] ?? null;

        return is_string($control) && in_array($control, self::REPLY_CONTROLS, true) ? $control : null;
    }

    /**
     * A link to show as a preview card under a text-only post.
     */
    private static function linkAttachment(PublishRequest $request): ?string
    {
        $link = $request->options['link_attachment'] ?? null;

        return is_string($link) && preg_match('~^https?://\S+$~i', $link) === 1 ? $link : null;
    }

    /**
     * The result of a publish step: the last part of the plan publishes the
     * target (as the first post of the thread), the others are checkpoints.
     */
    private function publishResult(int $part, int $count, string $id, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        // Only the first post's address is ever shown.
        $data = ['id' => $id, ...($part === 0 ? ['permalink' => $this->permalink($ctx, $id)] : [])];

        if ($part < $count - 1) {
            return StepResult::done($data);
        }

        $root = $part === 0 ? $data : $done->get(self::key(0, 'publish'));

        return StepResult::published((string) ($root['id'] ?? $id), $root['permalink'] ?? null, $data);
    }

    /**
     * The newest post (or reply) of the account with exactly this text, made since `$since`.
     */
    private function findPublished(ChannelContext $ctx, string $edge, string $text, CarbonImmutable $since): ?string
    {
        try {
            $recent = MetaGraph::get(self::LABEL, $this->url($ctx, "{$ctx->channel->external_id}/{$edge}"), $this->accessToken($ctx), [
                'fields' => 'id,text,timestamp',
                'since' => $since->getTimestamp(),
                'limit' => 25,
            ]);

            foreach ((array) ($recent['data'] ?? []) as $post) {
                if (trim((string) ($post['text'] ?? '')) === trim($text)
                    && is_string($post['id'] ?? null)
                    && CarbonImmutable::parse((string) ($post['timestamp'] ?? ''))->greaterThanOrEqualTo($since)) {
                    return $post['id'];
                }
            }
        } catch (\Throwable) {
            // Not being able to look is the same as not finding it.
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function createContainer(ChannelContext $ctx, array $body): string
    {
        $container = MetaGraph::post(self::LABEL, $this->url($ctx, "{$ctx->channel->external_id}/threads"), $this->accessToken($ctx), $body);
        $id = (string) ($container['id'] ?? '');

        if ($id === '') {
            throw new TransientError('Threads did not prepare the post. It will be tried again.');
        }

        return $id;
    }

    /**
     * Seconds to wait before looking at a container again; null when it is ready.
     *
     * @param  string  $firstStep  The first step that prepared this part of the post: where the plan starts over when a container has expired.
     *
     * @throws ConnectorException when Threads could not process the file.
     */
    private function containerWait(ChannelContext $ctx, string $containerId, bool $video, string $firstStep): ?int
    {
        $container = MetaGraph::get(self::LABEL, $this->url($ctx, $containerId), $this->accessToken($ctx), ['fields' => 'status,error_message']);
        $status = (string) ($container['status'] ?? '');

        return match ($status) {
            'FINISHED', 'PUBLISHED' => null,
            'ERROR' => throw new PermanentError('Threads could not process the media'.(is_string($container['error_message'] ?? null) ? ' ('.PlatformHttp::clip(strtolower(str_replace('_', ' ', $container['error_message']))).')' : '').'.', 'media_rejected'),
            // Containers live for 24 hours. Nothing was published from it, so it can be prepared again.
            'EXPIRED' => throw new RestartPlan($firstStep, 'The post prepared for Threads expired before it was published. Nothing was posted. Try again.'),
            default => $video ? 20 : 5,
        };
    }

    private static function stepId(Checkpoint $done, string $step, string $otherwise = 'The post was not prepared on Threads. Try again.'): string
    {
        $id = $done->get($step)['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : throw new PermanentError($otherwise, 'platform_rejected');
    }

    /**
     * The post's public address. Cosmetic: a failure here must never fail a post that is live.
     */
    private function permalink(ChannelContext $ctx, string $id): ?string
    {
        try {
            $url = MetaGraph::get(self::LABEL, $this->url($ctx, $id), $this->accessToken($ctx), ['fields' => 'permalink'])['permalink'] ?? null;
        } catch (ConnectorException) {
            return null;
        }

        return is_string($url) && $url !== '' ? $url : null;
    }

    private function url(ChannelContext $ctx, string $path): string
    {
        return $this->graphHost().'/'.self::version($ctx->app).'/'.ltrim($path, '/');
    }

    private static function version(AppCredentials $app): string
    {
        return $app->apiVersion ?? self::DEFAULT_API_VERSION;
    }
}
