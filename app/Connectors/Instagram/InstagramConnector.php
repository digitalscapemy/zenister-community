<?php

namespace App\Connectors\Instagram;

use App\Connectors\Contracts\InboxSource;
use App\Connectors\Contracts\InboxWebhooks;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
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
 * Instagram professional accounts through Instagram Login (no Facebook Page
 * needed): connect, long-lived token and its refresh, profile and health.
 *
 * Publishes today: one photo, a carousel of 2 to 20 photos and videos, and
 * one video as a Reel. Every post is a container that Instagram prepares
 * from a public address of the file, then a publish call; the publishing
 * limit of the account is checked first.
 *
 * Not built: stories, the route through a linked Facebook Page, and deleting
 * a post (the API has no call for it). The first comment is in
 * InstagramComments.
 */
final class InstagramConnector extends OAuth2Connector implements CommentsOnPosts, InboxSource, InboxWebhooks, Publisher
{
    /** The first comment under a published post (CommentsOnPosts). */
    use InstagramComments;

    /** Inbox (InboxSource, InboxWebhooks): comments and direct messages. */
    use InstagramInbox;

    use SwapsForLongLivedToken;

    public const DEFAULT_API_VERSION = 'v27.0';

    private const LABEL = 'Instagram';

    private const TEXT_MAX = 2200;

    private const MAX_CAROUSEL = 20;

    private const MAX_IMAGE_BYTES = 8 * 1024 * 1024;

    private const MAX_REEL_BYTES = 300 * 1024 * 1024;

    private const MAX_HASHTAGS = 30;

    private const MAX_MENTIONS = 20;

    private const VIDEO_TYPES = ['video/mp4', 'video/quicktime'];

    protected string $clientIdField = 'app_id';

    protected string $clientSecretField = 'app_secret';

    protected string $scopeSeparator = ',';

    protected string $kind = 'business';

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->definition(),
            postTypes: [
                new PostType('feed', 'Post', textMax: self::TEXT_MAX, mediaMin: 1, mediaMax: self::MAX_CAROUSEL),
                new PostType('reel', 'Reel', textMax: self::TEXT_MAX, mediaMin: 1, mediaMax: 1),
            ],
            features: ['firstComment' => true, 'thread' => false, 'deletePost' => false, 'nativeIdempotency' => false],
            connectHelp: 'Sign in with the Instagram professional account (Business or Creator) you want to post to. Personal accounts cannot be connected.',
            inbox: $this->inboxManifest(),
        );
    }

    protected function platform(): string
    {
        return 'instagram';
    }

    protected function authorizeUrl(AppCredentials $app): string
    {
        return 'https://www.instagram.com/oauth/authorize';
    }

    protected function tokenUrl(AppCredentials $app): string
    {
        return 'https://api.instagram.com/oauth/access_token';
    }

    protected function graphHost(): string
    {
        return 'https://graph.instagram.com';
    }

    protected function grantPrefix(): string
    {
        return 'ig';
    }

    protected function tokenBody(array $body): array
    {
        // Newer API versions wrap the answer: {"data": [{access_token, user_id, permissions}]}.
        return is_array($body['data'][0] ?? null) ? $body['data'][0] : $body;
    }

    protected function profile(string $accessToken, AppCredentials $app): ChannelProfile
    {
        $me = MetaGraph::get(
            self::LABEL,
            $this->graphHost().'/'.self::version($app).'/me',
            $accessToken,
            ['fields' => 'user_id,username,name,profile_picture_url,account_type'],
        );

        $username = (string) ($me['username'] ?? '');

        return new ChannelProfile(
            externalId: (string) ($me['user_id'] ?? $me['id'] ?? ''),
            name: (string) ($me['name'] ?? '') ?: $username,
            handle: $username !== '' ? "@{$username}" : null,
            avatarUrl: $me['profile_picture_url'] ?? null,
            profileUrl: $username !== '' ? "https://www.instagram.com/{$username}/" : null,
            metadata: ['account_type' => $me['account_type'] ?? null, 'login' => 'instagram'],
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
        if (! in_array($request->postType, ['feed', 'reel'], true)) {
            throw new NotImplementedYet(self::LABEL, "publishing a {$request->postType}");
        }

        if (($request->options['chain'] ?? []) !== []) {
            throw new NotImplementedYet(self::LABEL, 'publishing threads');
        }

        $media = $request->media;

        if ($media === []) {
            throw new InvalidInput('An Instagram post needs at least one photo or video.', 'media', 'media_required');
        }

        if (count($media) > self::MAX_CAROUSEL) {
            throw new InvalidInput('Instagram allows at most '.self::MAX_CAROUSEL.' photos and videos per post.', 'media', 'too_many_media');
        }

        if ($request->postType === 'reel' && (count($media) !== 1 || ! $media[0]->isVideo())) {
            throw new InvalidInput('A Reel is exactly one video.', 'media', 'media_type_not_supported');
        }

        if (preg_match_all('/#[\p{L}\p{N}_]+/u', $request->text) > self::MAX_HASHTAGS) {
            throw new InvalidInput('Instagram allows at most '.self::MAX_HASHTAGS.' hashtags in a caption.', 'text', 'too_many_hashtags');
        }

        if (preg_match_all('/@[A-Za-z0-9._]+/', $request->text) > self::MAX_MENTIONS) {
            throw new InvalidInput('Instagram allows at most '.self::MAX_MENTIONS.' @mentions in a caption.', 'text', 'too_many_mentions');
        }

        $single = count($media) === 1;

        foreach ($media as $file) {
            self::assertPublishable($file, feedPhoto: true);
        }

        // Asked first, so nothing is prepared for a post the account may not publish today.
        $steps = [new Step('limit', repeatable: true)];

        if (! $single) {
            foreach (array_keys($media) as $position) {
                // A second container for the same file is simply never used.
                $steps[] = new Step("media:{$position}:container", repeatable: true, payload: ['media' => $position]);
            }

            $steps[] = new Step('children:ready', repeatable: true);
        }

        $steps[] = new Step('container', repeatable: true);
        $steps[] = new Step('container:ready', repeatable: true);
        // Publishing a container twice is refused by Instagram, but an unanswered call is still asked about first.
        $steps[] = new Step('publish', repeatable: false);

        return new StepPlan(...$steps);
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $media = $request->media;
        $single = count($media) === 1;

        if (isset($step->payload['media']) && str_ends_with($step->key, ':container')) {
            $file = $media[(int) $step->payload['media']] ?? throw new NotImplementedYet(self::LABEL, "the publishing step [{$step->key}]");

            return StepResult::done(['id' => $this->createContainer($ctx, [
                'is_carousel_item' => true,
                ...($file->isVideo() ? ['media_type' => 'VIDEO', 'video_url' => $file->url] : ['image_url' => $file->url, 'alt_text' => self::altText($file)]),
            ])]);
        }

        switch ($step->key) {
            case 'limit':
                return $this->checkLimit($ctx);

            case 'children:ready':
                $slowest = null;

                foreach (array_keys($media) as $position) {
                    $wait = $this->containerWait($ctx, self::containerId($done, "media:{$position}:container"), $media[$position]->isVideo(), 'media:0:container');
                    $slowest = $wait === null ? $slowest : max($slowest ?? 0, $wait);
                }

                return $slowest === null ? StepResult::done() : StepResult::wait($slowest);

            case 'container':
                if ($single) {
                    $file = $media[0];

                    return StepResult::done(['id' => $this->createContainer($ctx, $file->isVideo()
                        ? ['media_type' => 'REELS', 'video_url' => $file->url, 'caption' => $request->text, 'share_to_feed' => true]
                        : ['image_url' => $file->url, 'caption' => $request->text, 'alt_text' => self::altText($file)])]);
                }

                return StepResult::done(['id' => $this->createContainer($ctx, [
                    'media_type' => 'CAROUSEL',
                    'children' => implode(',', array_map(fn (int $position) => self::containerId($done, "media:{$position}:container"), array_keys($media))),
                    'caption' => $request->text,
                ])]);

            case 'container:ready':
                $video = (bool) array_filter($media, fn (PublishMedia $file) => $file->isVideo());
                $wait = $this->containerWait($ctx, self::containerId($done, 'container'), $video, $single ? 'container' : 'media:0:container');

                return $wait === null ? StepResult::done() : StepResult::wait($wait);

            case 'publish':
                $published = MetaGraph::post(self::LABEL, $this->url($ctx, "{$ctx->channel->external_id}/media_publish"), $this->accessToken($ctx), [
                    'creation_id' => self::containerId($done, 'container'),
                ]);

                $id = (string) ($published['id'] ?? '');

                if ($id === '') {
                    // Answered without an ID: the container's status will say whether it went out.
                    throw new TransientError('Instagram did not confirm the post. It will be checked again.');
                }

                return StepResult::published($id, $this->permalink($ctx, $id), ['id' => $id]);
        }

        throw new NotImplementedYet(self::LABEL, "the publishing step [{$step->key}]");
    }

    /**
     * Did a publish that was started and never answered happen? The
     * container knows: PUBLISHED means it went out, FINISHED or IN_PROGRESS
     * that it certainly did not.
     *
     * A published container does not name the post it became, so the post
     * is looked up among the account's newest media by caption and time;
     * when it cannot be found, the container's ID stands in and there is no
     * link.
     */
    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        $containerId = $done->get('container')['id'] ?? null;
        $startedAt = $step->payload['started_at'] ?? null;

        if ($step->key !== 'publish' || ! is_string($containerId) || ! is_string($startedAt)) {
            return null;
        }

        $status = (string) ($this->graphGet($ctx, $containerId, ['fields' => 'status_code'])['status_code'] ?? '');

        if (in_array($status, ['FINISHED', 'IN_PROGRESS'], true)) {
            return StepResult::absent();
        }

        if ($status !== 'PUBLISHED') {
            return null;
        }

        try {
            $since = CarbonImmutable::parse($startedAt)->subMinutes(2);
            $recent = $this->graphGet($ctx, "{$ctx->channel->external_id}/media", ['fields' => 'id,caption,permalink,timestamp', 'limit' => 10]);

            foreach ((array) ($recent['data'] ?? []) as $post) {
                if (trim((string) ($post['caption'] ?? '')) === trim($request->text)
                    && is_string($post['id'] ?? null)
                    && CarbonImmutable::parse((string) ($post['timestamp'] ?? ''))->greaterThanOrEqualTo($since)) {
                    return StepResult::published($post['id'], $post['permalink'] ?? null, ['id' => $post['id']]);
                }
            }
        } catch (\Throwable) {
            // The post is out either way; only its link is unknown.
        }

        return StepResult::published($containerId, null, ['id' => $containerId, 'unconfirmed_id' => true]);
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        throw new NotImplementedYet(self::LABEL, 'deleting a published post');
    }

    public function resources(string $kind, ChannelContext $ctx, array $params = []): array
    {
        return [];
    }

    /**
     * Instagram counts API posts per rolling 24 hours and says how many are
     * left. At the limit the post waits; it does not fail.
     */
    private function checkLimit(ChannelContext $ctx): StepResult
    {
        $answer = $this->graphGet($ctx, "{$ctx->channel->external_id}/content_publishing_limit", ['fields' => 'quota_usage,config']);
        $usage = $answer['data'][0] ?? null;

        $used = is_array($usage) && is_numeric($usage['quota_usage'] ?? null) ? (int) $usage['quota_usage'] : null;
        $total = is_array($usage) && is_numeric($usage['config']['quota_total'] ?? null) ? (int) $usage['config']['quota_total'] : null;

        if ($used !== null && $total !== null && $total > 0 && $used >= $total) {
            throw new RateLimited("Instagram allows {$total} posts in 24 hours for this account and they are used up. The post will go out when there is room again.", 3600);
        }

        return StepResult::done(['quota_usage' => $used, 'quota_total' => $total]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function createContainer(ChannelContext $ctx, array $body): string
    {
        $container = MetaGraph::post(self::LABEL, $this->url($ctx, "{$ctx->channel->external_id}/media"), $this->accessToken($ctx), $body);
        $id = (string) ($container['id'] ?? '');

        if ($id === '') {
            throw new TransientError('Instagram did not prepare the media. It will be tried again.');
        }

        return $id;
    }

    /**
     * Seconds to wait before looking at a container again; null when it is ready.
     *
     * @param  string  $firstStep  The first step that prepared media for this post: where the plan starts over when a container has expired.
     *
     * @throws ConnectorException when Instagram could not process the file.
     */
    private function containerWait(ChannelContext $ctx, string $containerId, bool $video, string $firstStep): ?int
    {
        $container = $this->graphGet($ctx, $containerId, ['fields' => 'status_code,status']);
        $status = (string) ($container['status_code'] ?? '');

        return match ($status) {
            'FINISHED', 'PUBLISHED' => null,
            'ERROR' => throw new PermanentError('Instagram could not process the media'.(is_string($container['status'] ?? null) ? ': '.PlatformHttp::clip($container['status']) : '').'.', 'media_rejected'),
            // Containers live for 24 hours. Nothing was published from it, so it can be prepared again.
            'EXPIRED' => throw new RestartPlan($firstStep, 'The media prepared for Instagram expired before it was published. Nothing was posted. Try again.'),
            default => $video ? 20 : 5,
        };
    }

    private static function containerId(Checkpoint $done, string $step): string
    {
        $id = $done->get($step)['id'] ?? null;

        return is_string($id) && $id !== ''
            ? $id
            : throw new PermanentError('The media was not prepared on Instagram. Try again.', 'media_rejected');
    }

    private static function assertPublishable(PublishMedia $file, bool $feedPhoto): void
    {
        if ($file->isVideo()) {
            if (! in_array($file->mimeType, self::VIDEO_TYPES, true)) {
                throw new InvalidInput('Instagram accepts MP4 and MOV videos.', 'media', 'media_type_not_supported');
            }

            if ($file->sizeBytes !== null && $file->sizeBytes > self::MAX_REEL_BYTES) {
                throw new InvalidInput('Instagram accepts videos up to 300 MB.', 'media', 'media_too_large');
            }

            if ($file->durationMs !== null && ($file->durationMs < 3000 || $file->durationMs > 15 * 60 * 1000)) {
                throw new InvalidInput('Instagram videos must be between 3 seconds and 15 minutes long.', 'media', 'media_duration');
            }

            return;
        }

        if ($file->mimeType !== 'image/jpeg') {
            throw new InvalidInput('Instagram accepts JPEG photos only. Convert the image to JPEG first.', 'media', 'media_type_not_supported');
        }

        if ($file->sizeBytes !== null && $file->sizeBytes > self::MAX_IMAGE_BYTES) {
            throw new InvalidInput('Instagram accepts photos up to 8 MB. Use a smaller photo.', 'media', 'media_too_large');
        }

        if ($feedPhoto && $file->width !== null && $file->height !== null && $file->width > 0 && $file->height > 0) {
            $ratio = $file->width / $file->height;

            // 4:5 to 1.91:1, with a little room for rounding.
            if ($ratio < 0.79 || $ratio > 1.92) {
                throw new InvalidInput('Instagram photos must be between 4:5 (portrait) and 1.91:1 (landscape). Crop the photo first.', 'media', 'media_aspect_ratio');
            }
        }
    }

    private static function altText(PublishMedia $file): ?string
    {
        return $file->altText === null ? null : mb_substr($file->altText, 0, 1000);
    }

    /**
     * The post's public address. Cosmetic: a failure here must never fail a post that is live.
     */
    private function permalink(ChannelContext $ctx, string $mediaId): ?string
    {
        try {
            $url = $this->graphGet($ctx, $mediaId, ['fields' => 'permalink'])['permalink'] ?? null;
        } catch (ConnectorException) {
            return null;
        }

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function graphGet(ChannelContext $ctx, string $path, array $query = []): array
    {
        return MetaGraph::get(self::LABEL, $this->url($ctx, $path), $this->accessToken($ctx), $query);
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
