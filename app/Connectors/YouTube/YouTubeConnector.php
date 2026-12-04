<?php

namespace App\Connectors\YouTube;

use App\Connectors\Contracts\InboxSource;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\QuotaExceeded;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Exceptions\RestartPlan;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Manifest\OptionField;
use App\Connectors\Manifest\PostType;
use App\Connectors\OAuth\GoogleOAuthConnector;
use App\Connectors\Runtime\AppCredentials;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectedAccount;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PlatformHttp;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepPlan;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Connectors\Runtime\UploadWindow;
use App\Flows\Contracts\CommentsOnPosts;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * YouTube channels (Data API v3).
 *
 * Works today: connect (every channel of the Google login is a candidate),
 * refresh, profile and health; uploading one video as a Video or a Short
 * with title, description, tags, category, privacy, "made for kids" and
 * the other switches below, in chunks over a resumable session that
 * survives a worker dying or a retry; an optional custom thumbnail (add one
 * image next to the video); deleting a video; `resources('categories')`.
 *
 * Not built, and said so instead of faked: adding to a playlist, scheduling
 * on YouTube itself (`publishAt`), captions.
 *
 * Things YouTube decides, not us:
 * - a Short is just a vertical or square video of at most three minutes;
 *   there is no switch for it in the API. We check shape and length;
 * - videos uploaded through an API project Google has not audited may be
 *   locked to private, whatever privacy was asked for. The real privacy is
 *   read back after the upload and kept with the published step;
 * - every upload costs quota units of Zenister's Google project. When they
 *   run out the upload waits until the quota resets (QuotaExceeded).
 *
 * Disconnecting does not revoke the Google grant: one grant covers every
 * channel connected with the same Google login, here and in any other
 * workspace, and revoking it would cut them all off. The tokens are
 * deleted on our side.
 */
final class YouTubeConnector extends GoogleOAuthConnector implements CommentsOnPosts, InboxSource, Publisher
{
    /** The first comment under a published post (CommentsOnPosts). */
    use YouTubeComments;

    /** Inbox (InboxSource): comments on the channel's videos. */
    use YouTubeInbox;

    private const API = 'https://www.googleapis.com/youtube/v3';

    private const UPLOAD_API = 'https://www.googleapis.com/upload/youtube/v3';

    public const PRIVACY = ['public' => 'Public', 'unlisted' => 'Unlisted', 'private' => 'Private'];

    public const LICENSES = ['youtube' => 'Standard YouTube licence', 'creativeCommon' => 'Creative Commons (CC BY)'];

    private const MAX_TITLE = 100;

    /** Bytes, not characters. */
    private const MAX_DESCRIPTION_BYTES = 5000;

    /** For the whole list, counted YouTube's way (see `tagsLength()`). */
    private const MAX_TAGS_LENGTH = 500;

    private const MAX_VIDEO_BYTES = 256 * 1024 * 1024 * 1024;

    private const MAX_SHORT_SECONDS = 180;

    private const THUMBNAIL_TYPES = ['image/jpeg', 'image/png'];

    /** YouTube Studio's limit for a custom thumbnail. */
    private const MAX_THUMBNAIL_BYTES = 2 * 1024 * 1024;

    /** People & Blogs: YouTube's own default for an upload without a category. */
    private const DEFAULT_CATEGORY = '22';

    /** A multiple of 256 KiB, as the resumable protocol requires of every chunk but the last. */
    private const CHUNK_BYTES = 8 * 1024 * 1024;

    private const CHUNK_UNIT = 256 * 1024;

    protected string $kind = 'channel';

    protected function platform(): string
    {
        return 'youtube';
    }

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->definition(),
            postTypes: [
                // The post text is the description. The second file, if any, is the custom thumbnail.
                new PostType('video', 'Video', textMax: self::MAX_DESCRIPTION_BYTES, countBy: PostType::BYTES, mediaMin: 1, mediaMax: 2),
                new PostType('short', 'Short', textMax: self::MAX_DESCRIPTION_BYTES, countBy: PostType::BYTES, mediaMin: 1, mediaMax: 2),
            ],
            features: ['firstComment' => true, 'thread' => false, 'deletePost' => true, 'nativeIdempotency' => false],
            connectHelp: 'You will sign in with the Google account that owns or manages the YouTube channel.',
            inbox: $this->inboxManifest(),
            options: [
                new OptionField('title', 'Title', required: true, max: self::MAX_TITLE),
                new OptionField('privacy', 'Visibility', OptionField::SELECT, required: true, choices: self::PRIVACY,
                    help: 'YouTube may keep a video private until Google has audited Zenister, whatever is chosen here.'),
                new OptionField('made_for_kids', 'Made for kids', OptionField::BOOLEAN, required: true,
                    help: 'YouTube requires an answer for every video.'),
                new OptionField('tags', 'Tags', OptionField::TAGS, max: self::MAX_TAGS_LENGTH,
                    help: 'All tags together can be 500 characters.'),
                new OptionField('category_id', 'Category', OptionField::RESOURCE, resource: 'categories',
                    help: 'People & Blogs when left empty.'),
                new OptionField('notify_subscribers', 'Notify subscribers', OptionField::BOOLEAN, help: 'On unless switched off.'),
                new OptionField('embeddable', 'Allow embedding', OptionField::BOOLEAN, help: 'On unless switched off.'),
                new OptionField('license', 'Licence', OptionField::SELECT, choices: self::LICENSES),
                new OptionField('contains_synthetic_media', 'Altered or synthetic content', OptionField::BOOLEAN,
                    help: 'Realistic content that was made or changed with AI or other tools.'),
            ],
        );
    }

    public function health(ChannelContext $ctx): ChannelProfile
    {
        foreach ($this->channels($this->accessToken($ctx)) as $profile) {
            if ($profile->externalId === $ctx->channel->external_id) {
                return $profile;
            }
        }

        throw new AuthExpired('This Google account no longer manages the YouTube channel. Reconnect it with the right account.', 'account_mismatch');
    }

    public function revoke(ChannelContext $ctx): void
    {
        // On purpose nothing: see the class comment. One Google grant serves every
        // channel of the same login, and a connector cannot see the other channels.
    }

    public function channelLimits(ChannelContext $ctx): array
    {
        return [];
    }

    public function plan(PublishRequest $request): StepPlan
    {
        [, $thumbnail] = self::assertPublishable($request);
        // A changed file, title or setting is a new upload: its steps get new keys.
        $version = self::version($request);

        $steps = [
            // Opening a second session posts nothing: a video only exists once its last byte arrived.
            new Step("session:{$version}", repeatable: true),
            // Resumable: YouTube says how far it got, and gives the same answer again once it has everything.
            new Step("upload:{$version}", repeatable: true, payload: ['session' => "session:{$version}"]),
        ];

        if ($thumbnail !== null) {
            $steps[] = new Step("thumbnail:{$version}", repeatable: true, payload: ['upload' => "upload:{$version}"]);
        }

        $steps[] = new Step("check:{$version}", repeatable: true, payload: ['upload' => "upload:{$version}", 'thumbnail' => "thumbnail:{$version}"]);

        return new StepPlan(...$steps);
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        return match (true) {
            str_starts_with($step->key, 'session:') => $this->openSession($request, $ctx),
            str_starts_with($step->key, 'upload:') => $this->upload($request, $ctx, $done->get((string) ($step->payload['session'] ?? '')), (string) ($step->payload['session'] ?? '')),
            str_starts_with($step->key, 'thumbnail:') => $this->setThumbnail($request, $ctx, $done->get((string) ($step->payload['upload'] ?? ''))),
            str_starts_with($step->key, 'check:') => $this->check(
                $request,
                $ctx,
                $done->get((string) ($step->payload['upload'] ?? '')),
                $done->get((string) ($step->payload['thumbnail'] ?? '')),
            ),
            default => throw new NotImplementedYet('YouTube', "the publishing step [{$step->key}]"),
        };
    }

    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        // Every step can be repeated safely, so the engine never asks.
        return null;
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        // youtube.upload may add videos but not remove them.
        $scopes = (array) $ctx->channel->scopes;

        if ($scopes !== [] && array_intersect($scopes, ['https://www.googleapis.com/auth/youtube', 'https://www.googleapis.com/auth/youtube.force-ssl', 'https://www.googleapis.com/auth/youtubepartner']) === []) {
            throw new PermanentError('This connection may upload videos but not delete them. Delete the video in YouTube Studio, or reconnect the channel with the inbox permission.', 'permission_missing');
        }

        $url = self::API.'/videos';

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($this->accessToken($ctx))
            ->delete($url.'?'.http_build_query(['id' => $externalId])));

        if ($response->failed() && $response->status() !== 404) {
            throw $this->failure($response);
        }
    }

    public function resources(string $kind, ChannelContext $ctx, array $params = []): array
    {
        if ($kind !== 'categories') {
            return [];
        }

        $region = strtoupper((string) ($params['region'] ?? 'US'));

        $body = $this->get($ctx, self::API.'/videoCategories', [
            'part' => 'snippet',
            'regionCode' => preg_match('/^[A-Z]{2}$/', $region) ? $region : 'US',
        ]);

        $categories = [];

        foreach ((array) ($body['items'] ?? []) as $item) {
            // Some categories exist only for YouTube's own use.
            if (($item['snippet']['assignable'] ?? false) === true) {
                $categories[] = ['id' => (string) ($item['id'] ?? ''), 'name' => (string) ($item['snippet']['title'] ?? '')];
            }
        }

        return $categories;
    }

    /**
     * What can be uploaded today, checked while planning so it is caught
     * before scheduling. Answers the video and the thumbnail (or null).
     *
     * @return array{0: PublishMedia, 1: PublishMedia|null}
     */
    private static function assertPublishable(PublishRequest $request): array
    {
        if (! in_array($request->postType, ['video', 'short'], true)) {
            throw new NotImplementedYet('YouTube', "the post type [{$request->postType}]");
        }

        $options = $request->options;

        foreach (['playlist_id' => 'adding the video to a playlist', 'publish_at' => 'scheduling on YouTube itself (schedule the post in Zenister instead)'] as $option => $what) {
            if (($options[$option] ?? null) !== null && $options[$option] !== '') {
                throw new NotImplementedYet('YouTube', $what);
            }
        }

        $videos = array_values(array_filter($request->media, fn (PublishMedia $file) => $file->isVideo()));
        $images = array_values(array_filter($request->media, fn (PublishMedia $file) => $file->isImage()));

        if (count($videos) !== 1 || count($videos) + count($images) !== count($request->media) || count($images) > 1) {
            throw new InvalidInput('A YouTube post is exactly one video, with one image next to it if you want a custom thumbnail.', 'media', 'media_type_not_supported');
        }

        $video = $videos[0];
        $thumbnail = $images[0] ?? null;

        if ($video->sizeBytes === null || $video->sizeBytes < 1) {
            throw new InvalidInput('The size of this video is unknown. Upload it to the media library again.', 'media', 'media_rejected');
        }

        if ($video->sizeBytes > self::MAX_VIDEO_BYTES) {
            throw new InvalidInput('YouTube accepts videos up to 256 GB.', 'media', 'media_too_large');
        }

        if ($thumbnail !== null) {
            if (! in_array($thumbnail->mimeType, self::THUMBNAIL_TYPES, true)) {
                throw new InvalidInput('A YouTube thumbnail must be a JPEG or PNG image.', 'media', 'media_type_not_supported');
            }

            if ($thumbnail->sizeBytes !== null && $thumbnail->sizeBytes > self::MAX_THUMBNAIL_BYTES) {
                throw new InvalidInput('A YouTube thumbnail can be at most 2 MB.', 'media', 'media_too_large');
            }
        }

        // Shape and length are all that make a Short. Unknown facts (no ffprobe on the server) cannot be checked.
        if ($request->postType === 'short') {
            if ($video->width !== null && $video->height !== null && $video->width > $video->height) {
                throw new InvalidInput("A Short must be vertical or square. This video is {$video->width} x {$video->height}; post it as a Video instead.", 'media', 'media_aspect_ratio');
            }

            if ($video->durationMs !== null && $video->durationMs > self::MAX_SHORT_SECONDS * 1000) {
                throw new InvalidInput('A Short can be at most 3 minutes. This video is '.round($video->durationMs / 1000).' seconds; post it as a Video instead.', 'media', 'media_too_long');
            }
        }

        $title = $options['title'] ?? null;

        if (! is_string($title) || trim($title) === '') {
            throw new InvalidInput('A YouTube video needs a title.', 'options.title', 'option_required');
        }

        if (mb_strlen($title) > self::MAX_TITLE) {
            throw new InvalidInput('A YouTube title can be at most '.self::MAX_TITLE.' characters.', 'options.title', 'option_invalid');
        }

        if (strpbrk($title, '<>') !== false) {
            throw new InvalidInput('A YouTube title cannot contain < or >.', 'options.title', 'option_invalid');
        }

        if (strpbrk($request->text, '<>') !== false) {
            throw new InvalidInput('A YouTube description cannot contain < or >.', 'text', 'text_invalid');
        }

        if (! is_string($options['privacy'] ?? null) || ! array_key_exists($options['privacy'], self::PRIVACY)) {
            throw new InvalidInput('Choose who can see this video: public, unlisted or private.', 'options.privacy', 'option_required');
        }

        if (! is_bool($options['made_for_kids'] ?? null)) {
            throw new InvalidInput('YouTube needs to know whether this video is made for kids.', 'options.made_for_kids', 'option_required');
        }

        foreach (['notify_subscribers', 'embeddable', 'contains_synthetic_media'] as $switch) {
            if (isset($options[$switch]) && ! is_bool($options[$switch])) {
                throw new InvalidInput("The YouTube option [{$switch}] must be on or off.", "options.{$switch}", 'option_invalid');
            }
        }

        if (isset($options['license']) && ! array_key_exists((string) $options['license'], self::LICENSES)) {
            throw new InvalidInput('That is not a YouTube licence.', 'options.license', 'option_invalid');
        }

        if (isset($options['category_id']) && ! preg_match('/^\d{1,4}$/', (string) $options['category_id'])) {
            throw new InvalidInput('That is not a YouTube category.', 'options.category_id', 'option_invalid');
        }

        $tags = self::tags($options);

        foreach ($tags as $tag) {
            if (strpbrk($tag, '<>') !== false) {
                throw new InvalidInput('YouTube tags cannot contain < or >.', 'options.tags', 'option_invalid');
            }
        }

        if (self::tagsLength($tags) > self::MAX_TAGS_LENGTH) {
            throw new InvalidInput('All YouTube tags together can be at most '.self::MAX_TAGS_LENGTH.' characters (a tag with a space counts two more).', 'options.tags', 'option_invalid');
        }

        return [$video, $thumbnail];
    }

    /**
     * Step 1 of the resumable protocol: hand over the video's details and
     * get the session address the bytes go to.
     */
    private function openSession(PublishRequest $request, ChannelContext $ctx): StepResult
    {
        [$video] = self::assertPublishable($request);
        $options = $request->options;
        $url = self::UPLOAD_API.'/videos';

        $query = http_build_query([
            'uploadType' => 'resumable',
            'part' => 'snippet,status',
            'notifySubscribers' => ($options['notify_subscribers'] ?? true) === false ? 'false' : 'true',
        ]);

        $body = [
            'snippet' => array_filter([
                'title' => trim((string) $options['title']),
                'description' => $request->text,
                'tags' => self::tags($options),
                'categoryId' => (string) ($options['category_id'] ?? self::DEFAULT_CATEGORY),
            ], fn ($value) => $value !== [] && $value !== ''),
            'status' => array_filter([
                'privacyStatus' => $options['privacy'],
                'selfDeclaredMadeForKids' => $options['made_for_kids'],
                'embeddable' => $options['embeddable'] ?? null,
                'license' => $options['license'] ?? null,
                'containsSyntheticMedia' => $options['contains_synthetic_media'] ?? null,
            ], fn ($value) => $value !== null),
        ];

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($this->accessToken($ctx))
            ->withHeaders([
                'X-Upload-Content-Length' => (string) $video->sizeBytes,
                'X-Upload-Content-Type' => $video->mimeType,
            ])
            ->withBody((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json; charset=UTF-8')
            ->post("{$url}?{$query}"));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $session = $response->header('Location');

        if (! str_starts_with($session, 'https://')) {
            throw new TransientError('YouTube did not open an upload. It will be tried again.');
        }

        return StepResult::done(['uri' => $session, 'size' => (int) $video->sizeBytes]);
    }

    /**
     * Send the file for one window of time. Every run first asks the
     * session how many bytes it holds, so a run that was cut off, by the
     * window or by a crash, goes on from exactly there; a session that
     * already has everything answers with the video again instead of
     * making a second one.
     *
     * @param  array<string, mixed>  $session  What `session` returned.
     * @param  string  $sessionStep  The step that opened the session: where the plan starts over when YouTube has dropped it.
     */
    private function upload(PublishRequest $request, ChannelContext $ctx, array $session, string $sessionStep): StepResult
    {
        [$video] = self::assertPublishable($request);
        $uri = (string) ($session['uri'] ?? '');
        $size = (int) ($session['size'] ?? 0);

        if ($uri === '' || $size < 1 || $size !== (int) $video->sizeBytes) {
            throw new PermanentError('The YouTube upload was not started. Try again.', 'media_rejected');
        }

        $token = $this->accessToken($ctx);

        // "bytes */total" with no body = how far did you get?
        $response = PlatformHttp::send($this->label(), fn () => PlatformHttp::client()
            ->withToken($token)
            ->withHeaders(['Content-Range' => "bytes */{$size}"])
            ->withBody('', $video->mimeType)
            ->put($uri));

        $chunk = max(self::CHUNK_UNIT, intdiv(UploadWindow::chunkBytes(self::CHUNK_BYTES), self::CHUNK_UNIT) * self::CHUNK_UNIT);
        $window = new UploadWindow;
        $sent = 0;

        while (true) {
            if ($response->status() === 200 || $response->status() === 201) {
                $id = $response->json('id');

                if (! is_string($id) || $id === '') {
                    throw new TransientError('YouTube took the video but did not say which one it is. It will be asked again.');
                }

                return StepResult::done(['video_id' => $id]);
            }

            if ($response->status() === 404 || $response->status() === 410) {
                // The session is gone for good (they last about a week): only a new one can take the video.
                throw new RestartPlan($sessionStep, 'YouTube closed the upload before the whole video had arrived. Nothing was posted. Try again.', $response->status());
            }

            if ($response->status() !== 308) {
                throw $this->failure($response);
            }

            $offset = self::receivedBytes($response);

            if ($offset >= $size) {
                // It has every byte but has not answered with the video yet: ask once more next run.
                return StepResult::wait(2);
            }

            // Every run sends at least one chunk, so an upload always moves on.
            if ($sent > 0 && ! $window->open()) {
                return StepResult::wait(1);
            }

            $length = min($chunk, $size - $offset);
            $bytes = $video->bytes($offset, $length);

            if (strlen($bytes) !== $length) {
                throw new PermanentError('The video in the media library is shorter than it was when this post was made. Upload it again.', 'media_rejected');
            }

            $last = $offset + $length - 1;

            $response = PlatformHttp::send($this->label(), fn () => PlatformHttp::client()
                ->timeout(UploadWindow::chunkTimeout())
                ->withToken($token)
                ->withHeaders(['Content-Range' => "bytes {$offset}-{$last}/{$size}"])
                ->withBody($bytes, $video->mimeType)
                ->put($uri));

            unset($bytes);
            $sent++;
        }
    }

    /**
     * `thumbnails.set`. A refusal (the channel is not verified for custom
     * thumbnails, the image is not accepted) does not undo the upload: the
     * video keeps YouTube's own thumbnail and the reason is kept.
     *
     * @param  array<string, mixed>  $upload
     */
    private function setThumbnail(PublishRequest $request, ChannelContext $ctx, array $upload): StepResult
    {
        [, $thumbnail] = self::assertPublishable($request);
        $videoId = (string) ($upload['video_id'] ?? '');

        if ($thumbnail === null || $videoId === '') {
            return StepResult::done(['set' => false, 'reason' => 'no thumbnail']);
        }

        $url = self::UPLOAD_API.'/thumbnails/set?'.http_build_query(['videoId' => $videoId, 'uploadType' => 'media']);
        $bytes = $thumbnail->contents();

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($this->accessToken($ctx))
            ->withBody($bytes, $thumbnail->mimeType)
            ->post($url));

        if ($response->successful()) {
            return StepResult::done(['set' => true]);
        }

        $failure = $this->failure($response);

        // Our token, a rate limit or a hiccup: worth another try. Anything else is YouTube saying no.
        if ($failure->kind->isRetryable() || $failure instanceof AuthExpired && $failure->reason === 'token_revoked') {
            throw $failure;
        }

        return StepResult::done(['set' => false, 'reason' => $failure->getMessage()]);
    }

    /**
     * Read the video back: YouTube can refuse a file right after taking it
     * (a duplicate, a broken file), and it may have changed the privacy.
     *
     * @param  array<string, mixed>  $upload
     * @param  array<string, mixed>  $thumbnail
     */
    private function check(PublishRequest $request, ChannelContext $ctx, array $upload, array $thumbnail): StepResult
    {
        $videoId = (string) ($upload['video_id'] ?? '');

        if ($videoId === '') {
            throw new PermanentError('The video was not uploaded to YouTube. Try again.', 'media_rejected');
        }

        $body = $this->get($ctx, self::API.'/videos', ['part' => 'status', 'id' => $videoId]);

        // A video that was just made can take a moment to be listed. Saying "gone" too early would make someone upload it twice.
        if (($body['items'] ?? []) === []) {
            return StepResult::wait(5);
        }

        $status = (array) ($body['items'][0]['status'] ?? []);
        $state = (string) ($status['uploadStatus'] ?? '');

        if ($state === 'rejected') {
            throw new PermanentError(self::rejection((string) ($status['rejectionReason'] ?? '')), 'platform_rejected');
        }

        if ($state === 'failed') {
            throw new PermanentError(self::processingFailure((string) ($status['failureReason'] ?? '')), 'media_rejected');
        }

        if ($state === 'deleted') {
            throw new PermanentError('YouTube no longer has this video: it was removed right after the upload.', 'platform_rejected');
        }

        // "uploaded" = YouTube is still processing it; it shows up by itself when that is done.
        return StepResult::published(
            $videoId,
            $request->postType === 'short' ? "https://www.youtube.com/shorts/{$videoId}" : "https://www.youtube.com/watch?v={$videoId}",
            array_filter([
                'upload_status' => $state,
                'privacy' => $status['privacyStatus'] ?? null,
                'privacy_asked' => $request->options['privacy'] ?? null,
                'thumbnail' => $thumbnail === [] ? null : $thumbnail,
            ], fn ($value) => $value !== null),
        );
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws ConnectorException
     */
    private function get(ChannelContext $ctx, string $url, array $query): array
    {
        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->withToken($this->accessToken($ctx))->get($url, $query));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return (array) ($response->json() ?? []);
    }

    /**
     * The Data API's error reasons, in the engine's terms. The reason is
     * checked before the HTTP status: quota, a missing permission and a
     * plain refusal all come as 403.
     */
    private function failure(Response $response): ConnectorException
    {
        $status = $response->status();
        $reason = (string) ($response->json('error.errors.0.reason') ?? '');
        $detail = PlatformHttp::clip((string) ($response->json('error.message') ?? ''));

        return match (true) {
            in_array($reason, ['quotaExceeded', 'dailyLimitExceeded'], true) => new QuotaExceeded(
                'Zenister has used up its YouTube allowance for today. The upload goes on by itself once YouTube resets it (midnight, Pacific time).',
                self::secondsUntilQuotaReset(),
                $status,
            ),
            in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'uploadRateLimitExceeded'], true) || $status === 429 => new RateLimited('YouTube is limiting requests. It will be tried again.', PlatformHttp::retryAfter($response) ?? 60, $status),
            $reason === 'uploadLimitExceeded' => new PermanentError('This channel reached the number of videos YouTube lets it upload in a day. Try again tomorrow.', 'upload_limit', $status),
            $reason === 'youtubeSignupRequired' => new AuthExpired('This Google account has no YouTube channel any more. Reconnect with the account that owns the channel.', 'account_mismatch', $status),
            in_array($reason, ['authError', 'invalidCredentials'], true) || $status === 401 => new AuthExpired('YouTube no longer accepts this connection. Reconnect the channel.', 'token_revoked', $status),
            in_array($reason, ['insufficientPermissions', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT'], true) => new AuthExpired('Zenister was not given permission to do this on YouTube. Reconnect the channel and allow everything it asks for.', 'permission_missing', $status),
            $reason === 'invalidTitle' => new InvalidInput('YouTube does not accept this title.', 'options.title', 'option_invalid'),
            $reason === 'invalidDescription' => new InvalidInput('YouTube does not accept this description.', 'text', 'text_invalid'),
            $reason === 'invalidTags' => new InvalidInput('YouTube does not accept these tags.', 'options.tags', 'option_invalid'),
            $reason === 'invalidCategoryId' => new InvalidInput('YouTube does not accept this category for the channel.', 'options.category_id', 'option_invalid'),
            in_array($reason, ['forbiddenPrivacySetting', 'forbiddenLicenseSetting'], true) => new InvalidInput('YouTube does not allow this '.($reason === 'forbiddenPrivacySetting' ? 'visibility' : 'licence').' for the video.', $reason === 'forbiddenPrivacySetting' ? 'options.privacy' : 'options.license', 'option_invalid'),
            $status >= 500 || $reason === 'backendError' => new TransientError("YouTube is having problems (HTTP {$status}). Try again in a moment.", $status),
            default => new PermanentError('YouTube refused the request'.($detail !== '' ? ": {$detail}" : " (HTTP {$status})").'.', 'platform_rejected', $status),
        };
    }

    private static function rejection(string $reason): string
    {
        return match ($reason) {
            'duplicate' => 'YouTube refused the video: the channel already has this exact video.',
            'length' => 'YouTube refused the video: it is longer than this channel may upload. Verify the channel at youtube.com/verify for videos over 15 minutes.',
            'copyright', 'claim', 'trademark' => 'YouTube refused the video for a copyright or trademark reason.',
            'inappropriate', 'termsOfUse', 'legal' => "YouTube refused the video under its rules ({$reason}).",
            'uploaderAccountSuspended', 'uploaderAccountClosed' => 'YouTube refused the video: the channel is suspended or closed.',
            default => 'YouTube refused the video'.($reason !== '' ? " ({$reason})" : '').'.',
        };
    }

    private static function processingFailure(string $reason): string
    {
        return match ($reason) {
            'codec' => 'YouTube could not read this video: its codec is not supported.',
            'conversion' => 'YouTube could not convert this video.',
            'emptyFile', 'tooSmall' => 'YouTube says the video file is empty or too small.',
            'invalidFile' => 'YouTube says this is not a video file it can use.',
            default => 'YouTube could not process this video'.($reason !== '' ? " ({$reason})" : '').'.',
        };
    }

    /**
     * How many bytes a session holds, from the `Range` of a 308 answer
     * ("bytes=0-999999" = one million). No header = none yet.
     */
    private static function receivedBytes(Response $response): int
    {
        return preg_match('~bytes=0-(\d+)~', $response->header('Range'), $m) ? (int) $m[1] + 1 : 0;
    }

    /**
     * YouTube's daily quota resets at midnight Pacific time.
     */
    private static function secondsUntilQuotaReset(): int
    {
        $now = CarbonImmutable::now('America/Los_Angeles');

        return max(60, (int) $now->diffInSeconds($now->addDay()->startOfDay(), true) + 60);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private static function tags(array $options): array
    {
        $tags = [];

        foreach ((array) ($options['tags'] ?? []) as $tag) {
            if (is_string($tag) && trim($tag) !== '') {
                $tags[] = trim($tag);
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * The length YouTube holds against its 500 limit: the tags joined by
     * commas, and a tag with a space counted as if it were in quotes.
     *
     * @param  list<string>  $tags
     */
    private static function tagsLength(array $tags): int
    {
        $length = max(0, count($tags) - 1);

        foreach ($tags as $tag) {
            $length += mb_strlen($tag) + (str_contains($tag, ' ') ? 2 : 0);
        }

        return $length;
    }

    /**
     * Stable for the same content, different once the file or a setting
     * changes: an edited post must not resume the old upload.
     */
    private static function version(PublishRequest $request): string
    {
        $options = $request->options;
        unset($options['chain']);
        ksort($options);

        return substr(hash('sha256', (string) json_encode([
            $request->postType,
            $request->text,
            array_map(fn (PublishMedia $file) => [$file->id, $file->sizeBytes], $request->media),
            $options,
        ])), 0, 10);
    }

    protected function accounts(TokenSet $tokens, array $scopes, AppCredentials $app): array
    {
        $channels = $this->channels((string) $tokens->accessToken);

        if ($channels === []) {
            throw new InvalidInput('This Google account has no YouTube channel. Create one on YouTube, then connect again.', reason: 'no_account');
        }

        return array_map(fn (ChannelProfile $profile) => new ConnectedAccount($profile, $tokens, $this->kind, $scopes), $channels);
    }

    protected function profile(string $accessToken, AppCredentials $app): ChannelProfile
    {
        return $this->channels($accessToken)[0]
            ?? throw new InvalidInput('This Google account has no YouTube channel.', reason: 'no_account');
    }

    /**
     * Every channel the login manages (`channels.list?mine=true`, all pages).
     *
     * @return list<ChannelProfile>
     */
    private function channels(string $accessToken): array
    {
        $channels = [];
        $pageToken = null;

        // Ten pages of fifty is far more channels than one login manages.
        for ($page = 0; $page < 10; $page++) {
            $body = $this->getJson(self::API.'/channels', $accessToken, array_filter([
                'part' => 'snippet',
                'mine' => 'true',
                'maxResults' => 50,
                'pageToken' => $pageToken,
            ]));

            foreach ((array) ($body['items'] ?? []) as $item) {
                $snippet = (array) ($item['snippet'] ?? []);
                $customUrl = (string) ($snippet['customUrl'] ?? '');
                $id = (string) ($item['id'] ?? '');

                if ($id === '') {
                    continue;
                }

                $channels[] = new ChannelProfile(
                    externalId: $id,
                    name: (string) ($snippet['title'] ?? '') ?: 'YouTube channel',
                    handle: $customUrl !== '' ? $customUrl : null,
                    avatarUrl: $snippet['thumbnails']['default']['url'] ?? null,
                    profileUrl: $customUrl !== '' ? "https://www.youtube.com/{$customUrl}" : "https://www.youtube.com/channel/{$id}",
                );
            }

            $pageToken = is_string($body['nextPageToken'] ?? null) ? $body['nextPageToken'] : null;

            if ($pageToken === null) {
                break;
            }
        }

        return $channels;
    }
}
