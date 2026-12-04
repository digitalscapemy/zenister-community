<?php

namespace App\Connectors\Facebook;

use App\Connectors\Contracts\InboxSource;
use App\Connectors\Contracts\InboxWebhooks;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Manifest\PostType;
use App\Connectors\OAuth\MetaGraph;
use App\Connectors\OAuth\OAuth2Connector;
use App\Connectors\Runtime\AppCredentials;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectAttempt;
use App\Connectors\Runtime\ConnectedAccount;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PlatformHttp;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepPlan;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Flows\Contracts\CommentsOnPosts;
use App\Posts\PublishingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;

/**
 * Facebook Pages (Meta Graph API, Facebook Login).
 *
 * Connect: the sign-in is swapped for a long-lived user token, and every
 * Page the person can publish to comes back as its own account with its own
 * Page token (those do not expire). The framework lets the person choose.
 *
 * Publishes today, as a feed post: text, text with a link, one photo,
 * 2 to 10 photos, or one video (uploaded in chunks, then published when
 * Facebook has processed it). The first comment is in FacebookComments.
 * Not built: Reels, stories, mixing photos with a video.
 */
final class FacebookConnector extends OAuth2Connector implements CommentsOnPosts, InboxSource, InboxWebhooks, Publisher
{
    /** The first comment under a published post (CommentsOnPosts). */
    use FacebookComments;

    /** Inbox (InboxSource, InboxWebhooks): comments and Messenger. */
    use FacebookInbox;

    public const DEFAULT_API_VERSION = 'v27.0';

    private const LABEL = 'Facebook';

    private const GRAPH = 'https://graph.facebook.com';

    private const TEXT_MAX = 63206;

    private const MAX_PHOTOS = 10;

    private const MAX_PHOTO_BYTES = 10 * 1024 * 1024;

    /**
     * The largest video sent in one publishing step. The whole upload has
     * to fit inside one lease of the engine; see `uploadVideo()`.
     */
    private const MAX_VIDEO_BYTES = 200 * 1024 * 1024;

    private const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/bmp', 'image/tiff'];

    private const VIDEO_TYPES = ['video/mp4', 'video/quicktime'];

    /** Page tasks that allow publishing. */
    private const PUBLISH_TASKS = ['CREATE_CONTENT', 'MANAGE'];

    private const PAGE_FIELDS = 'id,name,username,link,category,picture{url}';

    protected string $clientIdField = 'app_id';

    protected string $clientSecretField = 'app_secret';

    protected string $scopeSeparator = ',';

    protected string $kind = 'page';

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->definition(),
            postTypes: [
                new PostType('feed', 'Post', textMax: self::TEXT_MAX, mediaMax: self::MAX_PHOTOS),
            ],
            features: ['firstComment' => true, 'thread' => false, 'deletePost' => true, 'nativeIdempotency' => false],
            connectHelp: 'Sign in with Facebook and allow the Pages you want to post to. You then choose which of them to connect.',
            inbox: $this->inboxManifest(),
        );
    }

    protected function platform(): string
    {
        return 'facebook';
    }

    protected function authorizeUrl(AppCredentials $app): string
    {
        return 'https://www.facebook.com/'.self::version($app).'/dialog/oauth';
    }

    protected function tokenUrl(AppCredentials $app): string
    {
        return self::GRAPH.'/'.self::version($app).'/oauth/access_token';
    }

    protected function authorizeParams(ConnectAttempt $attempt): array
    {
        // Facebook Login for Business: the permissions come from the configuration,
        // so no `scope` is sent (null drops it from the query). Sending one anyway
        // makes Meta refuse the login when it names a permission the app lacks.
        $configId = $attempt->app->get('config_id');

        return $configId === null ? [] : ['config_id' => $configId, 'scope' => null];
    }

    /**
     * Swap the short-lived user token for a long-lived one: Page tokens read
     * with a long-lived user token do not expire.
     */
    protected function afterExchange(array $payload, AppCredentials $app): array
    {
        $url = $this->tokenUrl($app);

        $response = PlatformHttp::send(self::LABEL, fn () => $this->http($url)->get($url, [
            'grant_type' => 'fb_exchange_token',
            'client_id' => $app->require($this->clientIdField),
            'client_secret' => $app->require($this->clientSecretField),
            'fb_exchange_token' => $payload['access_token'],
        ]));

        if ($response->failed() || ! is_string($response->json('access_token')) || $response->json('access_token') === '') {
            if ($response->status() >= 500) {
                throw new TransientError('Facebook is having problems (HTTP '.$response->status().'). Try again in a moment.', $response->status());
            }

            throw new InvalidInput('Facebook did not issue a long-lived token. Try connecting again.', reason: 'oauth_failed');
        }

        return [...$payload, 'access_token' => $response->json('access_token')];
    }

    /**
     * Every Page of the sign-in the person may publish to, each with its
     * own Page token. Which of them become channels is chosen afterwards.
     */
    protected function accounts(TokenSet $tokens, array $scopes, AppCredentials $app): array
    {
        $userToken = (string) $tokens->accessToken;
        $secret = $app->get($this->clientSecretField);
        $base = self::GRAPH.'/'.self::version($app);

        $me = MetaGraph::get(self::LABEL, "{$base}/me", $userToken, ['fields' => 'id,name'], $secret);
        $granted = $this->grantedPermissions($base, $userToken, $secret);

        $accounts = [];
        $after = null;

        // 100 Pages a call; 20 calls is far more than anyone manages.
        for ($page = 0; $page < 20; $page++) {
            $list = MetaGraph::get(self::LABEL, "{$base}/me/accounts", $userToken, array_filter([
                'fields' => self::PAGE_FIELDS.',access_token,tasks',
                'limit' => 100,
                'after' => $after,
            ]), $secret);

            foreach ((array) ($list['data'] ?? []) as $item) {
                $token = $item['access_token'] ?? null;
                $tasks = is_array($item['tasks'] ?? null) ? $item['tasks'] : null;

                if (! is_string($token) || $token === '' || ($tasks !== null && array_intersect($tasks, self::PUBLISH_TASKS) === [])) {
                    continue;
                }

                $accounts[] = new ConnectedAccount(
                    profile: self::pageProfile($item, ['meta_user_id' => (string) ($me['id'] ?? ''), 'tasks' => $tasks ?? []]),
                    // A Page token from a long-lived user token has no expiry and nothing to refresh.
                    tokens: new TokenSet(accessToken: $token),
                    kind: $this->kind,
                    scopes: $granted,
                );
            }

            $after = isset($list['paging']['next']) ? ($list['paging']['cursors']['after'] ?? null) : null;

            if (! is_string($after) || $after === '') {
                break;
            }
        }

        if ($accounts === []) {
            throw new InvalidInput('This Facebook login shared no Page you can publish to. Connect again and select at least one Page you manage.', reason: 'no_account');
        }

        return $accounts;
    }

    /**
     * With a Page token, `/me` is the Page itself.
     */
    protected function profile(string $accessToken, AppCredentials $app): ChannelProfile
    {
        $page = MetaGraph::get(self::LABEL, self::GRAPH.'/'.self::version($app).'/me', $accessToken, ['fields' => self::PAGE_FIELDS], $app->get($this->clientSecretField));

        return self::pageProfile($page);
    }

    public function health(ChannelContext $ctx): ChannelProfile
    {
        try {
            $page = $this->graphGet($ctx, $ctx->channel->external_id, ['fields' => self::PAGE_FIELDS]);
        } catch (ConnectorException $e) {
            throw MetaGraph::asHealth(self::LABEL, $e);
        }

        return self::pageProfile($page);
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

        if (($request->options['chain'] ?? []) !== []) {
            throw new NotImplementedYet(self::LABEL, 'publishing threads');
        }

        $media = $request->media;
        $videos = array_values(array_filter($media, fn (PublishMedia $file) => $file->isVideo()));

        if ($media === []) {
            if (trim($request->text) === '' && self::link($request) === null) {
                throw new InvalidInput('A Facebook post needs text, a link, a photo or a video.', 'text', 'text_required');
            }

            // Creating the post twice would post twice.
            return StepPlan::single('publish', repeatable: false);
        }

        if ($videos !== []) {
            if (count($media) > 1) {
                throw new InvalidInput('A Facebook post takes either photos or one video, not both.', 'media', 'media_type_not_supported');
            }

            self::assertVideo($videos[0]);

            return new StepPlan(
                // A second upload only leaves an unused upload session behind.
                new Step('video:upload', repeatable: true),
                // Finishing the session is what publishes the video.
                new Step('publish', repeatable: false),
            );
        }

        if (count($media) > self::MAX_PHOTOS) {
            throw new InvalidInput('Facebook allows at most '.self::MAX_PHOTOS.' photos per post.', 'media', 'too_many_media');
        }

        foreach ($media as $file) {
            self::assertPhoto($file);
        }

        if (count($media) === 1) {
            return StepPlan::single('publish', repeatable: false);
        }

        $steps = [];

        foreach (array_keys($media) as $position) {
            // An unpublished, temporary photo: uploading one twice does no harm.
            $steps[] = new Step("media:{$position}:upload", repeatable: true, payload: ['media' => $position]);
        }

        $steps[] = new Step('publish', repeatable: false);

        return new StepPlan(...$steps);
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $pageId = $ctx->channel->external_id;
        $media = $request->media;
        $video = $media !== [] && $media[0]->isVideo();

        if (isset($step->payload['media']) && str_ends_with($step->key, ':upload')) {
            $file = $media[(int) $step->payload['media']] ?? throw new NotImplementedYet(self::LABEL, "the publishing step [{$step->key}]");

            $photo = $this->graphPost($ctx, "{$pageId}/photos", [
                'url' => $file->url,
                'published' => false,
                'temporary' => true,
                'alt_text_custom' => $file->altText,
            ]);

            return StepResult::done(['id' => self::id($photo, 'The photo was not accepted by Facebook. Try again.')]);
        }

        return match (true) {
            $step->key === 'video:upload' && $video => StepResult::done($this->uploadVideo($media[0], $ctx)),
            $step->key === 'publish' && $video => $this->finishVideo($request, $ctx, $done),
            $step->key === 'publish' => $this->publishPost($request, $ctx, $done),
            default => throw new NotImplementedYet(self::LABEL, "the publishing step [{$step->key}]"),
        };
    }

    /**
     * Did a publish that was started and never answered happen?
     *
     * A post: the Page's own feed is read back; a post with exactly this
     * text made since the step started is ours. Without text there is
     * nothing safe to match on, so the answer is "cannot tell".
     *
     * A video: its status says whether the upload session was finished.
     */
    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        $startedAt = $step->payload['started_at'] ?? null;

        if ($step->key !== 'publish' || ! is_string($startedAt)) {
            return null;
        }

        if ($request->media !== [] && $request->media[0]->isVideo()) {
            $videoId = $done->get('video:upload')['video_id'] ?? null;

            if (! is_string($videoId)) {
                return null;
            }

            $status = (string) ($this->graphGet($ctx, $videoId, ['fields' => 'status'])['status']['video_status'] ?? '');

            // Past the upload = the session was finished. Anything else could be either.
            return in_array($status, ['processing', 'ready'], true) ? $this->videoPublished($ctx, $videoId) : null;
        }

        $text = trim($request->text);

        if ($text === '') {
            return null;
        }

        $since = CarbonImmutable::parse($startedAt)->subMinutes(2);

        $feed = $this->graphGet($ctx, "{$ctx->channel->external_id}/feed", [
            'fields' => 'id,message,created_time,permalink_url',
            'since' => $since->getTimestamp(),
            'limit' => 50,
        ]);

        foreach ((array) ($feed['data'] ?? []) as $post) {
            try {
                $createdAt = CarbonImmutable::parse((string) ($post['created_time'] ?? ''));
            } catch (\Throwable) {
                continue;
            }

            if (trim((string) ($post['message'] ?? '')) === $text && $createdAt->greaterThanOrEqualTo($since) && is_string($post['id'] ?? null)) {
                return StepResult::published($post['id'], $post['permalink_url'] ?? self::postUrl($post['id']), ['id' => $post['id']]);
            }
        }

        return StepResult::absent();
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        MetaGraph::delete(self::LABEL, $this->url($ctx, $externalId), $this->accessToken($ctx), $this->secret($ctx));
    }

    public function resources(string $kind, ChannelContext $ctx, array $params = []): array
    {
        return [];
    }

    /**
     * Text, text with a link, one photo, or several photos uploaded by the steps before.
     */
    private function publishPost(PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $pageId = $ctx->channel->external_id;
        $media = $request->media;

        if (count($media) === 1) {
            $photo = $this->graphPost($ctx, "{$pageId}/photos", [
                'url' => $media[0]->url,
                'caption' => $request->text,
                'alt_text_custom' => $media[0]->altText,
            ]);

            $id = is_string($photo['post_id'] ?? null) && $photo['post_id'] !== ''
                ? $photo['post_id']
                : self::id($photo, 'Facebook did not confirm the post. Check the Page before trying again.');

            return StepResult::published($id, $this->permalink($ctx, $id), ['id' => $id]);
        }

        $body = ['message' => $request->text];

        if ($media === []) {
            $body['link'] = self::link($request);
        } else {
            $body['attached_media'] = [];

            foreach (array_keys($media) as $position) {
                $photoId = $done->get("media:{$position}:upload")['id']
                    ?? throw new PermanentError('A photo was not uploaded to Facebook. Try again.', 'media_rejected');

                $body['attached_media'][] = ['media_fbid' => $photoId];
            }
        }

        $post = $this->graphPost($ctx, "{$pageId}/feed", $body);
        $id = self::id($post, 'Facebook did not confirm the post. Check the Page before trying again.');

        return StepResult::published($id, $this->permalink($ctx, $id), ['id' => $id]);
    }

    /**
     * Facebook's resumable upload (`upload_phase` on the Page's videos edge,
     * on graph.facebook.com: Meta retired graph-video.facebook.com for
     * uploads), all three calls of it but the last:
     * open a session, then send the file in the pieces Facebook asks for.
     * The file is read as a stream, one piece in memory at a time.
     *
     * The engine's lease covers one step, so the upload stops with a
     * temporary error rather than run past it; the next attempt starts a
     * fresh session.
     *
     * @return array{video_id: string, upload_session_id: string}
     */
    private function uploadVideo(PublishMedia $video, ChannelContext $ctx): array
    {
        if ($video->reader === null) {
            throw new NotImplementedYet(self::LABEL, 'uploading a video that cannot be read as a stream');
        }

        $deadline = microtime(true) + max(30, PublishingPolicy::leaseSeconds() - 30);
        $url = self::GRAPH.'/'.self::version($ctx->app)."/{$ctx->channel->external_id}/videos";
        $token = $this->accessToken($ctx);
        $proof = $this->secret($ctx) === null ? [] : ['appsecret_proof' => MetaGraph::proof($token, (string) $this->secret($ctx))];

        try {
            $stream = ($video->reader)();
        } catch (\Throwable) {
            throw new TransientError('The video could not be read from storage. It will be tried again.');
        }

        try {
            $size = $video->sizeBytes ?? (int) (fstat($stream)['size'] ?? 0);

            if ($size <= 0) {
                throw new TransientError('The video could not be read from storage. It will be tried again.');
            }

            $session = MetaGraph::post(self::LABEL, $url, $token, ['upload_phase' => 'start', 'file_size' => $size], $this->secret($ctx));

            $sessionId = (string) ($session['upload_session_id'] ?? '');
            $videoId = (string) ($session['video_id'] ?? '');
            $start = (int) ($session['start_offset'] ?? 0);
            $end = (int) ($session['end_offset'] ?? 0);

            if ($sessionId === '' || $videoId === '') {
                throw new TransientError('Facebook did not start the video upload. It will be tried again.');
            }

            $position = 0;

            // Facebook names the next piece after each one; equal offsets mean it has the whole file.
            while ($start < $end) {
                if (microtime(true) > $deadline) {
                    throw new TransientError('The video upload to Facebook is taking too long. It will be tried again.');
                }

                $chunk = self::readChunk($stream, $position, $start, $end - $start);
                $position = $start + strlen($chunk);

                $response = PlatformHttp::send(self::LABEL, function () use ($url, $token, $proof, $sessionId, $start, $chunk, $deadline) {
                    try {
                        return PlatformHttp::client()
                            ->withToken($token)
                            ->timeout((int) max(10, ceil($deadline - microtime(true)) + 20))
                            ->attach('video_file_chunk', $chunk, 'chunk.bin')
                            ->post($url, ['upload_phase' => 'transfer', 'upload_session_id' => $sessionId, 'start_offset' => (string) $start, ...$proof]);
                    } catch (ConnectionException) {
                        throw new TransientError('The video upload to Facebook was interrupted. It will be tried again.');
                    }
                });

                if ($response->failed() || is_array($response->json('error'))) {
                    throw MetaGraph::failure(self::LABEL, $response);
                }

                $next = (int) $response->json('start_offset', $end);
                $nextEnd = (int) $response->json('end_offset', $end);

                if ($next <= $start && $nextEnd > $next) {
                    throw new TransientError('Facebook did not accept a part of the video. It will be tried again.');
                }

                [$start, $end] = [$next, $nextEnd];
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return ['video_id' => $videoId, 'upload_session_id' => $sessionId];
    }

    /**
     * Close the upload session with the post's text. This is the call that
     * publishes. The target counts as published right here: Facebook
     * finishes processing on its own, and a processing failure after this
     * point is no longer reported (the post is not blocked on it).
     */
    private function finishVideo(PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $upload = $done->get('video:upload');

        if (! isset($upload['video_id'], $upload['upload_session_id'])) {
            throw new PermanentError('The video was not uploaded to Facebook. Try again.', 'media_rejected');
        }

        $url = self::GRAPH.'/'.self::version($ctx->app)."/{$ctx->channel->external_id}/videos";

        $answer = MetaGraph::post(self::LABEL, $url, $this->accessToken($ctx), [
            'upload_phase' => 'finish',
            'upload_session_id' => $upload['upload_session_id'],
            'description' => $request->text,
            'title' => is_string($request->options['title'] ?? null) ? mb_substr($request->options['title'], 0, 255) : null,
        ], $this->secret($ctx));

        if (($answer['success'] ?? false) !== true) {
            throw new TransientError('Facebook did not confirm the video. It will be checked again.');
        }

        return $this->videoPublished($ctx, (string) $upload['video_id']);
    }

    private function videoPublished(ChannelContext $ctx, string $videoId): StepResult
    {
        return StepResult::published($videoId, "https://www.facebook.com/{$ctx->channel->external_id}/videos/{$videoId}", ['video_id' => $videoId]);
    }

    /**
     * The bytes from `$offset`, at most `$length` of them. Facebook asks for
     * the pieces in order, so the stream is normally already there.
     *
     * @param  resource  $stream
     */
    private static function readChunk($stream, int $position, int $offset, int $length): string
    {
        if ($offset !== $position) {
            if ($offset < $position || fseek($stream, $offset) !== 0) {
                throw new TransientError('Facebook asked for a part of the video out of order. It will be tried again.');
            }
        }

        $chunk = '';

        while (strlen($chunk) < $length && ! feof($stream)) {
            $bytes = fread($stream, max(1, $length - strlen($chunk)));

            if ($bytes === false || $bytes === '') {
                break;
            }

            $chunk .= $bytes;
        }

        if ($chunk === '') {
            throw new TransientError('The video could not be read from storage. It will be tried again.');
        }

        return $chunk;
    }

    /**
     * The permissions the person really granted, so a missing one is said
     * at connect time. Empty when Facebook does not answer: nothing is
     * assumed then.
     *
     * @return list<string>
     */
    private function grantedPermissions(string $base, string $userToken, ?string $secret): array
    {
        try {
            $permissions = MetaGraph::get(self::LABEL, "{$base}/me/permissions", $userToken, [], $secret);
        } catch (ConnectorException) {
            return [];
        }

        $granted = [];

        foreach ((array) ($permissions['data'] ?? []) as $permission) {
            if (($permission['status'] ?? null) === 'granted' && is_string($permission['permission'] ?? null)) {
                $granted[] = $permission['permission'];
            }
        }

        return $granted;
    }

    /**
     * @param  array<string, mixed>  $page
     * @param  array<string, mixed>  $metadata
     */
    private static function pageProfile(array $page, array $metadata = []): ChannelProfile
    {
        $id = (string) ($page['id'] ?? '');
        $username = (string) ($page['username'] ?? '');

        return new ChannelProfile(
            externalId: $id,
            name: (string) ($page['name'] ?? '') ?: ($username !== '' ? $username : 'Facebook Page'),
            handle: $username !== '' ? "@{$username}" : null,
            avatarUrl: is_string($page['picture']['data']['url'] ?? null) ? $page['picture']['data']['url'] : null,
            profileUrl: is_string($page['link'] ?? null) && $page['link'] !== '' ? $page['link'] : "https://www.facebook.com/{$id}",
            metadata: [...$metadata, ...(isset($page['category']) ? ['category' => $page['category']] : [])],
        );
    }

    private static function assertPhoto(PublishMedia $file): void
    {
        if (! in_array($file->mimeType, self::PHOTO_TYPES, true)) {
            throw new InvalidInput('Facebook accepts JPEG, PNG, GIF, BMP and TIFF photos.', 'media', 'media_type_not_supported');
        }

        if ($file->sizeBytes !== null && $file->sizeBytes > self::MAX_PHOTO_BYTES) {
            throw new InvalidInput('Facebook accepts photos up to 10 MB. Use a smaller photo.', 'media', 'media_too_large');
        }
    }

    private static function assertVideo(PublishMedia $file): void
    {
        if (! in_array($file->mimeType, self::VIDEO_TYPES, true)) {
            throw new InvalidInput('Facebook accepts MP4 and MOV videos.', 'media', 'media_type_not_supported');
        }

        if ($file->sizeBytes !== null && $file->sizeBytes > self::MAX_VIDEO_BYTES) {
            throw new NotImplementedYet(self::LABEL, 'publishing videos larger than 200 MB');
        }
    }

    /**
     * The link to share with a text post, from the `link` option.
     */
    private static function link(PublishRequest $request): ?string
    {
        $link = $request->options['link'] ?? null;

        return is_string($link) && preg_match('~^https?://\S+$~i', $link) === 1 ? $link : null;
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private static function id(array $answer, string $otherwise): string
    {
        $id = $answer['id'] ?? null;

        if ((is_string($id) || is_int($id)) && (string) $id !== '') {
            return (string) $id;
        }

        // Answered without an ID: nobody can say whether it happened.
        throw new TransientError($otherwise);
    }

    /**
     * The post's public address. Cosmetic: a failure here must never fail a post that is live.
     */
    private function permalink(ChannelContext $ctx, string $postId): string
    {
        try {
            $url = $this->graphGet($ctx, $postId, ['fields' => 'permalink_url'])['permalink_url'] ?? null;
        } catch (ConnectorException) {
            $url = null;
        }

        return is_string($url) && $url !== '' ? $url : self::postUrl($postId);
    }

    private static function postUrl(string $postId): string
    {
        return 'https://www.facebook.com/'.$postId;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function graphGet(ChannelContext $ctx, string $path, array $query = []): array
    {
        return MetaGraph::get(self::LABEL, $this->url($ctx, $path), $this->accessToken($ctx), $query, $this->secret($ctx));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function graphPost(ChannelContext $ctx, string $path, array $body): array
    {
        return MetaGraph::post(self::LABEL, $this->url($ctx, $path), $this->accessToken($ctx), $body, $this->secret($ctx));
    }

    private function url(ChannelContext $ctx, string $path): string
    {
        return self::GRAPH.'/'.self::version($ctx->app).'/'.ltrim($path, '/');
    }

    private function secret(ChannelContext $ctx): ?string
    {
        return $ctx->app->get($this->clientSecretField);
    }

    private static function version(AppCredentials $app): string
    {
        return $app->apiVersion ?? self::DEFAULT_API_VERSION;
    }
}
