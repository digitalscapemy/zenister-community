<?php

namespace App\Connectors\TikTok;

use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\AppCredentialsError;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Exceptions\RestartPlan;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Manifest\OptionField;
use App\Connectors\Manifest\PostType;
use App\Connectors\OAuth\OAuth2Connector;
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
use App\Connectors\Runtime\UploadWindow;
use Illuminate\Http\Client\Response;

/**
 * TikTok accounts (Login Kit + Content Posting API v2).
 *
 * Works today: connect, refresh, profile and health, revoke; the creator's
 * own posting rules (`resources('creator_info')`, `resources('privacy_levels')`);
 * direct posts of one video (sent to TikTok in chunks, resumable) and of up
 * to 35 photos (TikTok pulls them from our storage address).
 *
 * Not built, and said so instead of faked: sending to the TikTok inbox as a
 * draft, and deleting a post (TikTok has no API for it).
 *
 * Two things TikTok decides, not us:
 * - an app that has not passed TikTok's audit can only post privately
 *   ("Only me"). Until an administrator ticks "audited" in /admin, only that
 *   choice is offered and anything else is refused before TikTok is called;
 * - photos (and any pull-from-URL) need the storage domain verified in the
 *   TikTok developer portal, and an HTTPS address TikTok can reach.
 *
 * Only `invalid_grant` means the refresh token is dead; every other refresh
 * failure is temporary and must not expire the channel (the base class
 * already works that way).
 */
final class TikTokConnector extends OAuth2Connector implements Publisher
{
    private const API = 'https://open.tiktokapis.com/v2';

    /** What to do about an upload that is gone and cannot be started again by itself. */
    private const DUPLICATE_ADVICE = 'Duplicate the post to send it again.';

    public const PRIVACY_LEVELS = [
        'PUBLIC_TO_EVERYONE' => 'Everyone',
        'MUTUAL_FOLLOW_FRIENDS' => 'Friends (followers you follow back)',
        'FOLLOWER_OF_CREATOR' => 'Followers',
        'SELF_ONLY' => 'Only me',
    ];

    /** Video caption: 2,200 UTF-16 code units. */
    private const MAX_CAPTION = 2200;

    /** Photo post: a title of 90 and a description of 4,000. */
    private const MAX_PHOTO_TITLE = 90;

    private const MAX_PHOTO_DESCRIPTION = 4000;

    private const MAX_PHOTOS = 35;

    private const MAX_PHOTO_BYTES = 20 * 1024 * 1024;

    /** "Maximum 1080p": the long side up to 1920, the short side up to 1080. */
    private const MAX_PHOTO_LONG_EDGE = 1920;

    private const MAX_PHOTO_SHORT_EDGE = 1080;

    private const PHOTO_TYPES = ['image/jpeg', 'image/webp'];

    private const VIDEO_TYPES = ['video/mp4', 'video/quicktime', 'video/webm'];

    private const VIDEO_CODECS = ['h264', 'hevc', 'vp8', 'vp9'];

    private const MAX_VIDEO_BYTES = 4 * 1024 * 1024 * 1024;

    /** What the API takes; the creator's own maximum (3, 5 or 10 minutes) is checked when posting. */
    private const MAX_VIDEO_SECONDS = 600;

    private const MIN_VIDEO_EDGE = 360;

    private const MAX_VIDEO_EDGE = 4096;

    private const MIN_FRAME_RATE = 23;

    private const MAX_FRAME_RATE = 60;

    /** TikTok takes chunks of 5 to 64 MB; a smaller file goes in one piece and the last chunk takes the rest. */
    private const CHUNK_BYTES = 10 * 1024 * 1024;

    /** Ask again this often while TikTok processes a post. */
    private const POLL_SECONDS = 5;

    protected string $clientIdField = 'client_key';

    protected string $clientIdParam = 'client_key';

    protected string $scopeSeparator = ',';

    protected function platform(): string
    {
        return 'tiktok';
    }

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->definition(),
            postTypes: [
                new PostType('video', 'Video', textMax: self::MAX_CAPTION, mediaMin: 1, mediaMax: 1),
                new PostType('photo', 'Photos', textMax: self::MAX_PHOTO_DESCRIPTION, mediaMin: 1, mediaMax: self::MAX_PHOTOS),
            ],
            features: ['firstComment' => false, 'thread' => false, 'deletePost' => false, 'nativeIdempotency' => false],
            connectHelp: 'You will sign in at TikTok and allow Zenister to post for you. Until TikTok has audited Zenister, posts can only be made visible to "Only me".',
            helpUrl: 'https://developers.tiktok.com/doc/content-sharing-guidelines',
            options: [
                new OptionField('privacy_level', 'Who can see it', OptionField::RESOURCE, required: true, resource: 'privacy_levels',
                    help: 'TikTok decides the choices for each account, and wants you to pick one every time. While Zenister is not audited by TikTok, only "Only me" is allowed.'),
                new OptionField('allow_comment', 'Allow comments', OptionField::BOOLEAN),
                new OptionField('allow_duet', 'Allow Duet', OptionField::BOOLEAN, help: 'Videos only.'),
                new OptionField('allow_stitch', 'Allow Stitch', OptionField::BOOLEAN, help: 'Videos only.'),
                new OptionField('brand_organic', 'Promotes your own brand', OptionField::BOOLEAN,
                    help: 'TikTok labels the post "Promotional content".'),
                new OptionField('brand_content', 'Paid partnership', OptionField::BOOLEAN,
                    help: 'Promotes another brand. TikTok labels it "Paid partnership"; it cannot be posted as "Only me".'),
                new OptionField('is_aigc', 'Made with AI', OptionField::BOOLEAN, help: 'TikTok labels the post as AI-generated.'),
                new OptionField('video_cover_timestamp_ms', 'Video cover (millisecond of the video)', OptionField::NUMBER, help: 'Videos only.'),
                new OptionField('title', 'Photo post title', max: self::MAX_PHOTO_TITLE, help: 'Photo posts only. The post text becomes the description.'),
                new OptionField('photo_cover_index', 'Cover photo (0 = the first)', OptionField::NUMBER, help: 'Photo posts only.'),
                new OptionField('auto_add_music', 'Let TikTok add music', OptionField::BOOLEAN, help: 'Photo posts only.'),
            ],
        );
    }

    public function revoke(ChannelContext $ctx): void
    {
        $url = self::API.'/oauth/revoke/';

        PlatformHttp::send($this->label(), fn () => $this->http($url)->asForm()->post($url, [
            'client_key' => $ctx->app->require('client_key'),
            'client_secret' => $ctx->app->require('client_secret'),
            'token' => $this->accessToken($ctx),
        ]));
    }

    public function channelLimits(ChannelContext $ctx): array
    {
        return [];
    }

    public function plan(PublishRequest $request): StepPlan
    {
        $kind = self::assertPublishable($request);
        // A changed video, caption or option is a new upload: its steps get new keys.
        $version = self::version($request);

        if ($kind === 'photo') {
            return new StepPlan(
                // TikTok starts posting as soon as it has the addresses: asking twice would post twice.
                new Step("photo:init:{$version}", repeatable: false),
                new Step("status:{$version}", repeatable: true, payload: ['after' => "photo:init:{$version}", 'kind' => 'photo']),
            );
        }

        return new StepPlan(
            // Nothing is posted until every byte has arrived, so asking for a second upload is harmless.
            new Step("video:init:{$version}", repeatable: true),
            new Step("video:upload:{$version}", repeatable: true, payload: ['after' => "video:init:{$version}"]),
            new Step("status:{$version}", repeatable: true, payload: ['after' => "video:init:{$version}", 'kind' => 'video']),
        );
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        try {
            return match (true) {
                str_starts_with($step->key, 'video:init:') => $this->initVideo($request, $ctx),
                str_starts_with($step->key, 'video:upload:') => $this->uploadVideo($request, $ctx, $done->get((string) ($step->payload['after'] ?? ''))),
                str_starts_with($step->key, 'photo:init:') => $this->initPhotos($request, $ctx),
                str_starts_with($step->key, 'status:') => $this->awaitPost($ctx, $done->get((string) ($step->payload['after'] ?? '')), (string) ($step->payload['kind'] ?? 'video')),
                default => throw new NotImplementedYet('TikTok', "the publishing step [{$step->key}]"),
            };
        } catch (PermanentError $e) {
            $opened = (string) ($step->payload['after'] ?? '');

            // A video upload that died posted nothing, so a new upload can take its place. A photo
            // post cannot: TikTok was already asked to publish it, and asking again could post twice.
            if ($e->reason === 'upload_session_lost' && str_starts_with($opened, 'video:init:')) {
                throw new RestartPlan($opened, str_replace(self::DUPLICATE_ADVICE, 'Try again.', $e->getMessage()), $e->httpStatus);
            }

            throw $e;
        }
    }

    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        // A photo post whose request got no answer: TikTok gave us no ID to ask
        // about and has no "list my recent posts" for this permission. Nobody can tell.
        return null;
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        throw new NotImplementedYet('TikTok', 'deleting a post (TikTok has no API for it; delete it in the TikTok app)');
    }

    public function resources(string $kind, ChannelContext $ctx, array $params = []): array
    {
        if ($kind !== 'creator_info' && $kind !== 'privacy_levels') {
            return [];
        }

        $creator = $this->creatorInfo($ctx);
        $audited = self::audited($ctx->app);
        $levels = [];

        foreach ($creator['privacy_level_options'] as $level) {
            $levels[] = [
                'id' => $level,
                'name' => self::PRIVACY_LEVELS[$level] ?? $level,
                'available' => $audited || $level === 'SELF_ONLY',
            ];
        }

        if ($kind === 'privacy_levels') {
            // Only what can really be posted with today.
            return array_values(array_filter($levels, fn (array $level) => $level['available']));
        }

        return [[
            'id' => 'creator_info',
            'name' => $creator['creator_nickname'] ?? $ctx->channel->name,
            'username' => $creator['creator_username'] ?? null,
            'avatar' => $creator['creator_avatar_url'] ?? null,
            'privacy_levels' => $levels,
            'comment_disabled' => $creator['comment_disabled'],
            'duet_disabled' => $creator['duet_disabled'],
            'stitch_disabled' => $creator['stitch_disabled'],
            'max_video_post_duration_sec' => $creator['max_video_post_duration_sec'],
            'audited' => $audited,
            'notice' => $audited ? null : self::unauditedNotice(),
        ]];
    }

    /**
     * What can be posted today. Said while planning, so it is caught before
     * scheduling. Answers "video" or "photo".
     */
    private static function assertPublishable(PublishRequest $request): string
    {
        if (! in_array($request->postType, ['video', 'photo'], true)) {
            throw new NotImplementedYet('TikTok', "the post type [{$request->postType}]");
        }

        if (($request->options['mode'] ?? 'direct') !== 'direct') {
            throw new NotImplementedYet('TikTok', 'sending a post to the TikTok inbox as a draft');
        }

        $options = $request->options;
        $privacy = $options['privacy_level'] ?? null;

        if (! is_string($privacy) || $privacy === '') {
            throw new InvalidInput('Choose who can see this TikTok post.', 'options.privacy_level', 'option_required');
        }

        if (! array_key_exists($privacy, self::PRIVACY_LEVELS)) {
            throw new InvalidInput('That is not a TikTok privacy setting.', 'options.privacy_level', 'option_invalid');
        }

        foreach (['allow_comment', 'allow_duet', 'allow_stitch', 'brand_organic', 'brand_content', 'is_aigc', 'auto_add_music'] as $switch) {
            if (isset($options[$switch]) && ! is_bool($options[$switch])) {
                throw new InvalidInput("The TikTok option [{$switch}] must be on or off.", "options.{$switch}", 'option_invalid');
            }
        }

        if (($options['brand_content'] ?? false) === true && $privacy === 'SELF_ONLY') {
            throw new InvalidInput('A paid partnership cannot be posted as "Only me". Pick another audience or switch the partnership label off.', 'options.privacy_level', 'option_invalid');
        }

        $videos = array_values(array_filter($request->media, fn (PublishMedia $file) => $file->isVideo()));

        if ($request->postType === 'video') {
            if (count($request->media) !== 1 || count($videos) !== 1) {
                throw new InvalidInput('A TikTok video post is exactly one video. For pictures, post as "Photos".', 'media', 'media_type_not_supported');
            }

            self::assertVideo($videos[0], $options);

            return 'video';
        }

        if ($videos !== [] || $request->media === []) {
            throw new InvalidInput('A TikTok photo post is made of pictures only (1 to '.self::MAX_PHOTOS.').', 'media', 'media_type_not_supported');
        }

        if (count($request->media) > self::MAX_PHOTOS) {
            throw new InvalidInput('TikTok allows at most '.self::MAX_PHOTOS.' photos per post.', 'media', 'too_many_media');
        }

        foreach ($request->media as $index => $photo) {
            self::assertPhoto($photo, $index);
        }

        $title = $options['title'] ?? '';

        if (! is_string($title) || mb_strlen($title) > self::MAX_PHOTO_TITLE) {
            throw new InvalidInput('A TikTok photo post title can be at most '.self::MAX_PHOTO_TITLE.' characters.', 'options.title', 'option_invalid');
        }

        $cover = $options['photo_cover_index'] ?? 0;

        if (! is_int($cover) || $cover < 0 || $cover >= count($request->media)) {
            throw new InvalidInput('The cover photo must be one of the photos of this post.', 'options.photo_cover_index', 'option_invalid');
        }

        return 'photo';
    }

    /**
     * TikTok's video rules, checked against what the media library measured.
     * A fact that is unknown (no ffprobe on the server) is not checked here;
     * TikTok then has the last word after the upload.
     *
     * @param  array<string, mixed>  $options
     */
    private static function assertVideo(PublishMedia $video, array $options): void
    {
        if (! in_array($video->mimeType, self::VIDEO_TYPES, true)) {
            throw new InvalidInput('TikTok accepts MP4, MOV and WebM videos.', 'media', 'media_type_not_supported');
        }

        if ($video->sizeBytes === null || $video->sizeBytes < 1) {
            throw new InvalidInput('The size of this video is unknown. Upload it to the media library again.', 'media', 'media_rejected');
        }

        if ($video->sizeBytes > self::MAX_VIDEO_BYTES) {
            throw new InvalidInput('TikTok accepts videos up to 4 GB.', 'media', 'media_too_large');
        }

        if ($video->durationMs !== null && $video->durationMs > self::MAX_VIDEO_SECONDS * 1000) {
            throw new InvalidInput('TikTok accepts videos up to 10 minutes. This one is '.self::minutes($video->durationMs).'.', 'media', 'media_too_long');
        }

        foreach (['width' => $video->width, 'height' => $video->height] as $side => $pixels) {
            if ($pixels !== null && ($pixels < self::MIN_VIDEO_EDGE || $pixels > self::MAX_VIDEO_EDGE)) {
                throw new InvalidInput("TikTok accepts videos from 360 to 4096 pixels on each side. This one is {$video->width} x {$video->height}.", 'media', 'media_dimensions');
            }
        }

        $rate = $video->probe['frame_rate'] ?? null;

        if (is_numeric($rate) && ((float) $rate < self::MIN_FRAME_RATE || (float) $rate > self::MAX_FRAME_RATE)) {
            throw new InvalidInput('TikTok accepts videos with 23 to 60 frames per second. This one has '.round((float) $rate, 2).'.', 'media', 'media_frame_rate');
        }

        $codec = $video->probe['video_codec'] ?? null;

        if (is_string($codec) && ! in_array($codec, self::VIDEO_CODECS, true)) {
            throw new InvalidInput("TikTok accepts H.264, H.265, VP8 and VP9 video. This one is {$codec}.", 'media', 'media_codec');
        }

        $cover = $options['video_cover_timestamp_ms'] ?? 0;

        if (! is_int($cover) || $cover < 0 || ($video->durationMs !== null && $cover > $video->durationMs)) {
            throw new InvalidInput('The video cover must be a moment inside the video, in milliseconds.', 'options.video_cover_timestamp_ms', 'option_invalid');
        }
    }

    private static function assertPhoto(PublishMedia $photo, int $index): void
    {
        if (! in_array($photo->mimeType, self::PHOTO_TYPES, true)) {
            throw new InvalidInput('TikTok accepts JPEG and WebP photos (not PNG or GIF).', "media.{$index}", 'media_type_not_supported');
        }

        if ($photo->sizeBytes !== null && $photo->sizeBytes > self::MAX_PHOTO_BYTES) {
            throw new InvalidInput('TikTok accepts photos up to 20 MB.', "media.{$index}", 'media_too_large');
        }

        if ($photo->width !== null && $photo->height !== null
            && (max($photo->width, $photo->height) > self::MAX_PHOTO_LONG_EDGE || min($photo->width, $photo->height) > self::MAX_PHOTO_SHORT_EDGE)) {
            // Resizing for a platform (a media variant) is not built yet, so say it instead of sending a photo TikTok refuses.
            throw new InvalidInput("TikTok accepts photos up to 1080 x 1920 pixels. This one is {$photo->width} x {$photo->height}; use a smaller copy.", "media.{$index}", 'media_dimensions');
        }
    }

    /**
     * `POST /post/publish/video/init/` with FILE_UPLOAD: TikTok answers with
     * the post's `publish_id` and the address the bytes go to (valid one hour).
     */
    private function initVideo(PublishRequest $request, ChannelContext $ctx): StepResult
    {
        $video = $request->media[0];
        $size = (int) $video->sizeBytes;
        $creator = $this->checkedCreator($request, $ctx);

        if ($video->durationMs !== null && $creator['max_video_post_duration_sec'] > 0 && $video->durationMs > $creator['max_video_post_duration_sec'] * 1000) {
            throw new InvalidInput('This TikTok account can post videos up to '.self::minutes($creator['max_video_post_duration_sec'] * 1000).'. This one is '.self::minutes($video->durationMs).'.', 'media', 'media_too_long');
        }

        [$chunk, $chunks] = self::chunking($size);
        $options = $request->options;

        $data = $this->api($ctx, '/post/publish/video/init/', [
            'post_info' => array_filter([
                'title' => $request->text,
                'privacy_level' => $options['privacy_level'],
                // TikTok's rule: interactions are off unless the person switched them on, and never on when the creator has them off.
                'disable_comment' => ! (($options['allow_comment'] ?? false) === true) || $creator['comment_disabled'],
                'disable_duet' => ! (($options['allow_duet'] ?? false) === true) || $creator['duet_disabled'],
                'disable_stitch' => ! (($options['allow_stitch'] ?? false) === true) || $creator['stitch_disabled'],
                'video_cover_timestamp_ms' => isset($options['video_cover_timestamp_ms']) ? (int) $options['video_cover_timestamp_ms'] : null,
                'brand_content_toggle' => ($options['brand_content'] ?? false) === true,
                'brand_organic_toggle' => ($options['brand_organic'] ?? false) === true,
                'is_aigc' => ($options['is_aigc'] ?? false) === true ? true : null,
            ], fn ($value) => $value !== null && $value !== ''),
            'source_info' => [
                'source' => 'FILE_UPLOAD',
                'video_size' => $size,
                'chunk_size' => $chunk,
                'total_chunk_count' => $chunks,
            ],
        ]);

        $publishId = $data['publish_id'] ?? null;
        $uploadUrl = $data['upload_url'] ?? null;

        if (! is_string($publishId) || $publishId === '' || ! is_string($uploadUrl) || ! str_starts_with($uploadUrl, 'https://')) {
            throw new TransientError('TikTok did not say where to send the video. It will be tried again.');
        }

        return StepResult::done([
            'publish_id' => $publishId,
            'upload_url' => $uploadUrl,
            'video_size' => $size,
            'chunk_size' => $chunk,
            'total_chunks' => $chunks,
        ]);
    }

    /**
     * Send the video chunk by chunk, for one window of time. TikTok says how
     * many bytes it has (`uploaded_bytes`), so a run that was cut off, by
     * the window or by a crash, goes on from there and nothing is sent twice.
     *
     * @param  array<string, mixed>  $session  What `video:init` returned.
     */
    private function uploadVideo(PublishRequest $request, ChannelContext $ctx, array $session): StepResult
    {
        $publishId = (string) ($session['publish_id'] ?? '');
        $uploadUrl = (string) ($session['upload_url'] ?? '');
        $size = (int) ($session['video_size'] ?? 0);
        $chunk = (int) ($session['chunk_size'] ?? 0);
        $chunks = (int) ($session['total_chunks'] ?? 0);
        $video = $request->media[0] ?? null;

        if ($publishId === '' || $uploadUrl === '' || $size < 1 || $chunk < 1 || $chunks < 1 || $video === null) {
            throw new PermanentError('The TikTok upload was not started. Try again.', 'media_rejected');
        }

        $status = $this->status($ctx, $publishId);

        if ($status['status'] === 'FAILED') {
            throw self::postFailure($status['fail_reason']);
        }

        // Everything arrived already (an earlier run was cut off after the last chunk).
        if ($status['status'] === 'PUBLISH_COMPLETE' || $status['uploaded_bytes'] >= $size) {
            return StepResult::done(['uploaded_bytes' => $size]);
        }

        if ($status['status'] !== 'PROCESSING_UPLOAD') {
            throw new TransientError('TikTok did not say how much of the video it has. It will be tried again.');
        }

        $offset = $status['uploaded_bytes'];
        $window = new UploadWindow;
        $realigned = false;

        while ($offset < $size) {
            if ($offset % $chunk !== 0) {
                throw self::sessionLost('TikTok holds a part of the video that does not line up with what we sent.');
            }

            $index = intdiv($offset, $chunk);
            // The last chunk carries what is left over.
            $length = $index >= $chunks - 1 ? $size - $offset : $chunk;
            $bytes = $video->bytes($offset, $length);

            if (strlen($bytes) !== $length) {
                throw new PermanentError('The video in the media library is shorter than it was when this post was made. Upload it again.', 'media_rejected');
            }

            $last = $offset + $length - 1;

            $response = PlatformHttp::send($this->label(), fn () => PlatformHttp::client()
                ->timeout(UploadWindow::chunkTimeout())
                ->withHeaders(['Content-Range' => "bytes {$offset}-{$last}/{$size}"])
                ->withBody($bytes, $video->mimeType)
                ->put($uploadUrl));

            unset($bytes);

            if ($response->status() === 416 && ! $realigned) {
                // "That is not where I am": TikTok names the bytes it holds, go on from there once.
                $held = self::heldBytes($response);

                if ($held === null) {
                    throw self::sessionLost('TikTok lost track of the upload.');
                }

                $offset = $held;
                $realigned = true;

                continue;
            }

            if ($response->status() === 403 || $response->status() === 404) {
                throw self::sessionLost('TikTok closed the upload before the whole video had arrived (its upload address is only valid for an hour).');
            }

            if (! in_array($response->status(), [201, 206], true)) {
                throw PlatformHttp::failure($this->label(), $response, 'the video upload was refused');
            }

            $offset = $last + 1;

            if ($response->status() === 201) {
                break;
            }

            if ($offset < $size && ! $window->open()) {
                return StepResult::wait(1);
            }
        }

        return StepResult::done(['uploaded_bytes' => $size]);
    }

    /**
     * `POST /post/publish/content/init/`: a photo post. TikTok fetches the
     * photos itself and posts them, so this is the moment of no return.
     */
    private function initPhotos(PublishRequest $request, ChannelContext $ctx): StepResult
    {
        $creator = $this->checkedCreator($request, $ctx);
        $options = $request->options;
        $urls = [];

        foreach ($request->media as $photo) {
            if (! str_starts_with($photo->url, 'https://')) {
                throw new AppCredentialsError('TikTok fetches photos from our media storage, which must have a public HTTPS address on a domain verified with TikTok. That is not set up yet.');
            }

            $urls[] = $photo->url;
        }

        $data = $this->api($ctx, '/post/publish/content/init/', array_filter([
            'media_type' => 'PHOTO',
            'post_mode' => 'DIRECT_POST',
            'post_info' => array_filter([
                'title' => is_string($options['title'] ?? null) ? $options['title'] : null,
                'description' => $request->text,
                'privacy_level' => $options['privacy_level'],
                'disable_comment' => ! (($options['allow_comment'] ?? false) === true) || $creator['comment_disabled'],
                'auto_add_music' => ($options['auto_add_music'] ?? false) === true,
                'brand_content_toggle' => ($options['brand_content'] ?? false) === true,
                'brand_organic_toggle' => ($options['brand_organic'] ?? false) === true,
            ], fn ($value) => $value !== null && $value !== ''),
            'source_info' => [
                'source' => 'PULL_FROM_URL',
                'photo_cover_index' => (int) ($options['photo_cover_index'] ?? 0),
                'photo_images' => $urls,
            ],
            'is_aigc' => ($options['is_aigc'] ?? false) === true ? true : null,
        ], fn ($value) => $value !== null));

        $publishId = $data['publish_id'] ?? null;

        if (! is_string($publishId) || $publishId === '') {
            // TikTok said "ok" without an ID: the post may exist, and we cannot follow it.
            throw new TransientError('TikTok accepted the photos but did not say which post it made.');
        }

        return StepResult::done(['publish_id' => $publishId]);
    }

    /**
     * `POST /post/publish/status/fetch/` until TikTok has posted or refused.
     *
     * @param  array<string, mixed>  $session
     */
    private function awaitPost(ChannelContext $ctx, array $session, string $kind): StepResult
    {
        $publishId = (string) ($session['publish_id'] ?? '');

        if ($publishId === '') {
            throw new PermanentError('The TikTok post was not started. Try again.', 'platform_rejected');
        }

        $status = $this->status($ctx, $publishId);

        if ($status['status'] === 'FAILED') {
            throw self::postFailure($status['fail_reason']);
        }

        if ($status['status'] !== 'PUBLISH_COMPLETE') {
            return StepResult::wait(self::POLL_SECONDS);
        }

        // Only a public post that passed moderation has an ID of its own; a private one keeps TikTok's publish ID.
        $postId = $status['post_ids'][0] ?? null;
        $username = ltrim((string) ($ctx->meta('username') ?? $ctx->channel->handle ?? ''), '@');

        return StepResult::published(
            $postId ?? $publishId,
            $postId !== null && $username !== '' ? "https://www.tiktok.com/@{$username}/{$kind}/{$postId}" : null,
            ['publish_id' => $publishId, 'post_id' => $postId],
        );
    }

    /**
     * The creator's posting rules, fresh, with this post's choices held
     * against them. TikTok asks for this right before every post.
     *
     * @return array{creator_username: string|null, creator_nickname: string|null, creator_avatar_url: string|null, privacy_level_options: list<string>, comment_disabled: bool, duet_disabled: bool, stitch_disabled: bool, max_video_post_duration_sec: int}
     */
    private function checkedCreator(PublishRequest $request, ChannelContext $ctx): array
    {
        $privacy = (string) $request->options['privacy_level'];

        if (! self::audited($ctx->app) && $privacy !== 'SELF_ONLY') {
            throw new InvalidInput(self::unauditedNotice(), 'options.privacy_level', 'app_not_audited');
        }

        $creator = $this->creatorInfo($ctx);

        if (! in_array($privacy, $creator['privacy_level_options'], true)) {
            $allowed = implode(', ', array_map(fn (string $level) => self::PRIVACY_LEVELS[$level] ?? $level, $creator['privacy_level_options']));

            throw new InvalidInput('This TikTok account cannot post to "'.(self::PRIVACY_LEVELS[$privacy] ?? $privacy)."\". It allows: {$allowed}.", 'options.privacy_level', 'option_invalid');
        }

        return $creator;
    }

    /**
     * `POST /post/publish/creator_info/query/`.
     *
     * @return array{creator_username: string|null, creator_nickname: string|null, creator_avatar_url: string|null, privacy_level_options: list<string>, comment_disabled: bool, duet_disabled: bool, stitch_disabled: bool, max_video_post_duration_sec: int}
     */
    private function creatorInfo(ChannelContext|string $ctx): array
    {
        $data = $this->api($ctx, '/post/publish/creator_info/query/', []);

        return [
            'creator_username' => is_string($data['creator_username'] ?? null) ? $data['creator_username'] : null,
            'creator_nickname' => is_string($data['creator_nickname'] ?? null) ? $data['creator_nickname'] : null,
            'creator_avatar_url' => is_string($data['creator_avatar_url'] ?? null) ? $data['creator_avatar_url'] : null,
            'privacy_level_options' => array_values(array_filter((array) ($data['privacy_level_options'] ?? []), 'is_string')),
            'comment_disabled' => ($data['comment_disabled'] ?? false) === true,
            'duet_disabled' => ($data['duet_disabled'] ?? false) === true,
            'stitch_disabled' => ($data['stitch_disabled'] ?? false) === true,
            'max_video_post_duration_sec' => (int) ($data['max_video_post_duration_sec'] ?? 0),
        ];
    }

    /**
     * @return array{status: string, fail_reason: string, uploaded_bytes: int, post_ids: list<string>}
     */
    private function status(ChannelContext $ctx, string $publishId): array
    {
        $data = $this->api($ctx, '/post/publish/status/fetch/', ['publish_id' => $publishId]);

        return [
            'status' => (string) ($data['status'] ?? ''),
            'fail_reason' => (string) ($data['fail_reason'] ?? ''),
            'uploaded_bytes' => max(0, (int) ($data['uploaded_bytes'] ?? 0)),
            // (sic) TikTok's spelling. IDs are 64-bit numbers: keep them as strings.
            'post_ids' => array_values(array_map('strval', array_filter((array) ($data['publicaly_available_post_id'] ?? []), 'is_scalar'))),
        ];
    }

    /**
     * POST a Content Posting API call and return its `data`.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws ConnectorException
     */
    private function api(ChannelContext|string $ctx, string $path, array $body): array
    {
        $url = self::API.$path;
        $token = is_string($ctx) ? $ctx : $this->accessToken($ctx);

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($token)
            // An empty body must still be a JSON object.
            ->withBody((string) json_encode($body === [] ? new \stdClass : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json; charset=UTF-8')
            ->post($url));

        $code = (string) ($response->json('error.code') ?? '');

        if ($response->failed() || ($code !== '' && $code !== 'ok')) {
            throw $this->apiFailure($response, $code);
        }

        // Post IDs do not fit a float: decode big numbers as strings.
        $decoded = json_decode($response->body(), true, 512, JSON_BIGINT_AS_STRING);

        return is_array($decoded) && is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
    }

    /**
     * TikTok's error codes, in the engine's terms. Codes are checked before
     * the HTTP status: several refusals come as 403 or even 200.
     */
    private function apiFailure(Response $response, string $code): ConnectorException
    {
        $status = $response->status();
        $detail = PlatformHttp::clip((string) ($response->json('error.message') ?? ''));

        return match (true) {
            $code === 'access_token_invalid' => new AuthExpired('TikTok no longer accepts this connection. Reconnect the channel.', 'token_revoked', $status),
            $code === 'scope_not_authorized' => new AuthExpired('TikTok was not given permission to post for this account. Reconnect the channel and allow posting.', 'permission_missing', $status),
            $code === 'rate_limit_exceeded' => new RateLimited('TikTok is limiting requests. It will be tried again.', PlatformHttp::retryAfter($response) ?? 60, $status),
            $code === 'spam_risk_too_many_posts' => new RateLimited('This TikTok account reached its posting limit for today. It will be tried again later.', 3600, $status),
            $code === 'spam_risk_too_many_pending_share' => new RateLimited('This TikTok account has too many unfinished uploads today. It will be tried again later.', 3600, $status),
            $code === 'reached_active_user_cap' => new RateLimited('Zenister reached the number of TikTok accounts it may post for today. It will be tried again later.', 3600, $status),
            $code === 'unaudited_client_can_only_post_to_private_accounts' => new InvalidInput(self::unauditedNotice(), 'options.privacy_level', 'app_not_audited'),
            $code === 'privacy_level_option_mismatch' => new InvalidInput('This TikTok account does not allow that audience. Pick another one.', 'options.privacy_level', 'option_invalid'),
            $code === 'url_ownership_unverified' => new AppCredentialsError('TikTok has not verified the domain our media is served from, so it will not fetch photos from it. An administrator has to verify it in the TikTok developer portal.', $status),
            $code === 'spam_risk_user_banned_from_posting' => new PermanentError('TikTok has blocked this account from posting.', 'platform_rejected', $status),
            $code === 'invalid_publish_id', $code === 'token_not_authorized_for_specified_publish_id' => self::sessionLost('TikTok no longer knows this upload.'),
            $status === 401 => new AuthExpired('TikTok no longer accepts this connection. Reconnect the channel.', 'token_revoked', $status),
            $status === 429 => new RateLimited('TikTok is limiting requests. It will be tried again.', PlatformHttp::retryAfter($response) ?? 60, $status),
            $status >= 500 || $code === 'internal_error' => new TransientError("TikTok is having problems (HTTP {$status}). Try again in a moment.", $status),
            default => new PermanentError('TikTok refused the post'.($detail !== '' ? ": {$detail}" : ($code !== '' ? " ({$code})" : " (HTTP {$status})")).'.', 'platform_rejected', $status),
        };
    }

    /**
     * Why TikTok dropped a post it had accepted (`fail_reason`).
     */
    private static function postFailure(string $reason): ConnectorException
    {
        return match ($reason) {
            'file_format_check_failed' => new PermanentError('TikTok does not accept this file format.', 'media_rejected'),
            'duration_check_failed' => new PermanentError('TikTok refused the video for its length: too short or too long for this account.', 'media_rejected'),
            'frame_rate_check_failed' => new PermanentError('TikTok does not accept the frame rate of this video (it wants 23 to 60 frames per second).', 'media_rejected'),
            'picture_size_check_failed' => new PermanentError('TikTok does not accept the size of this picture or video.', 'media_rejected'),
            'video_pull_failed', 'photo_pull_failed' => new PermanentError('TikTok could not fetch the media from our storage. Try again; if it keeps failing an administrator should check the verified media domain.', 'media_rejected'),
            'auth_removed' => new AuthExpired('Zenister was removed from this TikTok account while the post was processed. Reconnect the channel.', 'token_revoked'),
            'spam_risk_too_many_posts' => new PermanentError('This TikTok account reached its posting limit for today. Post it again tomorrow, or from the TikTok app.', 'platform_rejected'),
            'spam_risk_user_banned_from_posting' => new PermanentError('TikTok has blocked this account from posting.', 'platform_rejected'),
            'spam_risk_text' => new PermanentError('TikTok refused the caption as spam or risky. Change the text.', 'platform_rejected'),
            'spam_risk' => new PermanentError('TikTok refused this post as risky.', 'platform_rejected'),
            // The upload is spent: a retry of the same steps would only ask about the same dead post.
            default => self::sessionLost('TikTok could not finish this post'.($reason !== '' ? " ({$reason})" : '').'.'),
        };
    }

    /**
     * The upload this target was working on is gone on TikTok's side. For a
     * video, `run()` turns this into "start the plan again from the upload's
     * first step". For photos the finished steps stay, so "retry" would ask
     * about the same dead post again: say what does help.
     */
    private static function sessionLost(string $what): PermanentError
    {
        return new PermanentError("{$what} Nothing was posted. ".self::DUPLICATE_ADVICE, 'upload_session_lost');
    }

    /**
     * The bytes TikTok holds, from the `Content-Range` of a 416 answer
     * ("bytes 0-10485759/31457280" = it has the first 10,485,760).
     */
    private static function heldBytes(Response $response): ?int
    {
        $header = $response->header('Content-Range');

        if (preg_match('~bytes\s+\d+-(\d+)/~', $header, $m)) {
            return (int) $m[1] + 1;
        }

        return preg_match('~bytes\s+\*/~', $header) ? 0 : null;
    }

    /**
     * Chunk size and count for a file, by TikTok's rules: the count is the
     * size divided by the chunk size, rounded down, and the last chunk
     * carries the rest.
     *
     * @return array{0: int, 1: int}
     */
    private static function chunking(int $size): array
    {
        $chunk = UploadWindow::chunkBytes(self::CHUNK_BYTES);

        // A file that fits one chunk is one chunk of its own size (TikTok wants that for anything under 5 MB).
        if ($size <= $chunk) {
            return [$size, 1];
        }

        return [$chunk, max(1, intdiv($size, $chunk))];
    }

    /**
     * Stable for the same content, different once the media, caption or an
     * option changes: an edited post must not resume the old upload.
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

    private static function audited(AppCredentials $app): bool
    {
        return filter_var($app->get('audited'), FILTER_VALIDATE_BOOLEAN);
    }

    private static function unauditedNotice(): string
    {
        return 'TikTok has not audited Zenister yet, and until then it only lets us post as "Only me" (private). Pick "Only me", then change the audience in the TikTok app.';
    }

    private static function minutes(int $milliseconds): string
    {
        $seconds = (int) round($milliseconds / 1000);

        return $seconds < 60 ? "{$seconds} seconds" : intdiv($seconds, 60).' min '.($seconds % 60).' s';
    }

    protected function authorizeUrl(AppCredentials $app): string
    {
        return 'https://www.tiktok.com/v2/auth/authorize/';
    }

    protected function tokenUrl(AppCredentials $app): string
    {
        return self::API.'/oauth/token/';
    }

    protected function profile(string $accessToken, AppCredentials $app): ChannelProfile
    {
        $body = $this->getJson(self::API.'/user/info/', $accessToken, [
            'fields' => 'open_id,union_id,avatar_url,display_name',
        ]);

        $user = (array) ($body['data']['user'] ?? []);
        $metadata = ['union_id' => $user['union_id'] ?? null];
        $username = null;

        // The @name and the account's own posting rules. Extra: a profile without them still connects.
        try {
            $creator = $this->creatorInfo($accessToken);
            $username = $creator['creator_username'];

            $metadata = [...$metadata,
                'username' => $username,
                'privacy_level_options' => $creator['privacy_level_options'],
                'max_video_post_duration_sec' => $creator['max_video_post_duration_sec'],
            ];
        } catch (AuthExpired $e) {
            // A dead token is a failed health check, not a missing extra.
            if ($e->reason !== 'permission_missing') {
                throw $e;
            }
        } catch (ConnectorException) {
            // Rate limit, posting cap, TikTok hiccup: the profile itself is fine.
        }

        return new ChannelProfile(
            externalId: (string) ($user['open_id'] ?? ''),
            name: (string) ($user['display_name'] ?? '') ?: 'TikTok account',
            handle: $username !== null && $username !== '' ? "@{$username}" : null,
            avatarUrl: $user['avatar_url'] ?? null,
            profileUrl: $username !== null && $username !== '' ? "https://www.tiktok.com/@{$username}" : null,
            metadata: $metadata,
        );
    }
}
