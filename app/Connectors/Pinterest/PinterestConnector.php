<?php

namespace App\Connectors\Pinterest;

use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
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
use App\Connectors\Runtime\MediaBytes;
use App\Connectors\Runtime\PlatformHttp;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepPlan;
use App\Connectors\Runtime\StepResult;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Pinterest accounts (API v5).
 *
 * Works today: connect, refresh, profile and health, boards and board
 * sections for the composer, image Pins, carousel Pins (2 to 5 images),
 * video Pins (register, upload, wait for processing), delete.
 *
 * Every Pin goes to a board: `board_id` is a required option, checked while
 * planning so a post without one is never scheduled.
 *
 * Pinterest has no endpoint to revoke a token, so a disconnect only forgets
 * it here.
 */
final class PinterestConnector extends OAuth2Connector implements Publisher
{
    private const API = 'https://api.pinterest.com/v5';

    private const MAX_IMAGES = 5;

    private const MAX_IMAGE_BYTES = 20 * 1_048_576;

    /** Images up to this size travel inside the request; larger ones are fetched by Pinterest. */
    private const MAX_INLINE_IMAGE_BYTES = 8 * 1_048_576;

    private const MAX_VIDEO_BYTES = 2048 * 1_048_576;

    private const MAX_VIDEO_MS = 900_000;

    private const MIN_VIDEO_MS = 4000;

    private const MAX_TITLE = 100;

    private const MAX_DESCRIPTION = 800;

    private const MAX_LINK = 2048;

    private const MAX_ALT_TEXT = 500;

    private const POLL_SECONDS = 10;

    /** The types Pinterest takes inside a request; the others only by address. */
    private const INLINE_IMAGE_TYPES = ['image/jpeg', 'image/png'];

    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp', 'image/tiff'];

    private const VIDEO_TYPES = ['video/mp4', 'video/quicktime', 'video/x-m4v'];

    protected string $clientIdField = 'app_id';

    protected string $clientSecretField = 'app_secret';

    protected string $scopeSeparator = ',';

    protected bool $basicAuth = true;

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->definition(),
            postTypes: [
                new PostType('pin', 'Pin', textMax: self::MAX_DESCRIPTION, mediaMin: 1, mediaMax: self::MAX_IMAGES),
            ],
            features: ['firstComment' => false, 'thread' => false, 'deletePost' => true, 'nativeIdempotency' => false],
            options: [
                new OptionField('board_id', 'Board', OptionField::RESOURCE, required: true, resource: 'boards'),
                new OptionField('board_section_id', 'Section', OptionField::RESOURCE, resource: 'board_sections', dependsOn: 'board_id'),
                new OptionField('title', 'Title', max: self::MAX_TITLE),
                new OptionField('link', 'Destination link', OptionField::URL, max: self::MAX_LINK),
                new OptionField('alt_text', 'Alt text', OptionField::TEXTAREA, max: self::MAX_ALT_TEXT,
                    help: 'Left empty, the alt text of the first image is used.'),
                new OptionField('cover_image_key_frame_time', 'Video cover (second of the video)', OptionField::NUMBER,
                    help: 'Which moment of a video becomes its cover. The first second when left empty.'),
            ],
        );
    }

    public function channelLimits(ChannelContext $ctx): array
    {
        return [];
    }

    public function plan(PublishRequest $request): StepPlan
    {
        self::options($request);
        $kind = self::kind($request->media);

        if ($kind !== 'video') {
            return StepPlan::single('create_pin');
        }

        return new StepPlan(
            // Registering and uploading again only leaves an unused upload behind.
            new Step('media:0:upload', payload: ['op' => 'upload']),
            new Step('media:0:ready', payload: ['op' => 'ready']),
            // Creating the Pin twice would pin twice.
            new Step('create_pin', repeatable: false),
        );
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        return match ($step->key) {
            'media:0:upload' => $this->uploadVideo($request->media[0] ?? throw new NotImplementedYet('Pinterest', "the publishing step [{$step->key}]"), $ctx),
            'media:0:ready' => $this->awaitVideo($done, $ctx),
            'create_pin' => $this->createPin($request, $ctx, $done),
            default => throw new NotImplementedYet('Pinterest', "the publishing step [{$step->key}]"),
        };
    }

    /**
     * Did the Pin get created? The account's Pins are read back: one on this
     * board with this title and description, created since the step
     * started, is ours. Only a listing that was read to its end can say the
     * Pin is NOT there: Pinterest does not promise an order.
     */
    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        $startedAt = $step->payload['started_at'] ?? null;

        if ($step->key !== 'create_pin' || ! is_string($startedAt)) {
            return null;
        }

        $options = self::options($request);
        $since = CarbonImmutable::parse($startedAt)->subMinutes(2);
        $url = self::API.'/pins';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->get($url, ['page_size' => 250]));

        if (in_array($response->status(), [401, 429], true) || $response->serverError()) {
            throw $this->failure($response);
        }

        if ($response->failed() || ! is_array($response->json('items'))) {
            return null;
        }

        foreach ($response->json('items') as $pin) {
            try {
                $createdAt = CarbonImmutable::parse((string) ($pin['created_at'] ?? ''));
            } catch (Throwable) {
                continue;
            }

            if (is_string($pin['id'] ?? null)
                && (string) ($pin['board_id'] ?? '') === $options['board_id']
                && trim((string) ($pin['description'] ?? '')) === trim($request->text)
                && trim((string) ($pin['title'] ?? '')) === trim((string) $options['title'])
                && $createdAt->greaterThanOrEqualTo($since)) {
                return self::published($pin['id']);
            }
        }

        return ($response->json('bookmark') ?? '') === '' ? StepResult::absent() : null;
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        $url = self::API.'/pins/'.rawurlencode($externalId);

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->delete($url));

        if ($response->failed() && $response->status() !== 404) {
            throw $this->failure($response);
        }
    }

    /**
     * `boards`: the account's boards. `board_sections`: the sections of
     * `$params['board_id']`.
     */
    public function resources(string $kind, ChannelContext $ctx, array $params = []): array
    {
        if ($kind === 'boards') {
            return array_map(fn (array $board) => [
                'id' => (string) ($board['id'] ?? ''),
                'name' => (string) ($board['name'] ?? ''),
                'privacy' => $board['privacy'] ?? null,
                'description' => $board['description'] ?? null,
                'image' => $board['media']['image_cover_url'] ?? null,
            ], $this->pages(self::API.'/boards', $ctx));
        }

        if ($kind === 'board_sections') {
            $board = (string) ($params['board_id'] ?? '');

            if (! preg_match('/^[\w-]{1,64}$/', $board)) {
                throw new InvalidInput('Pick a board first.', 'options.board_id', 'option_required');
            }

            return array_map(fn (array $section) => [
                'id' => (string) ($section['id'] ?? ''),
                'name' => (string) ($section['name'] ?? ''),
                'board_id' => $board,
            ], $this->pages(self::API."/boards/{$board}/sections", $ctx));
        }

        return [];
    }

    protected function platform(): string
    {
        return 'pinterest';
    }

    protected function authorizeUrl(AppCredentials $app): string
    {
        return 'https://www.pinterest.com/oauth/';
    }

    protected function tokenUrl(AppCredentials $app): string
    {
        return self::API.'/oauth/token';
    }

    /**
     * Apps created before September 2025 still get the old kind of refresh
     * token (one year, not renewable) unless they ask for the continuous one.
     */
    protected function requestToken(AppCredentials $app, array $params, bool $connecting): array
    {
        return parent::requestToken($app, [...$params, 'continuous_refresh' => 'true'], $connecting);
    }

    protected function profile(string $accessToken, AppCredentials $app): ChannelProfile
    {
        $url = self::API.'/user_account';
        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->withToken($accessToken)->get($url));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $me = (array) $response->json();
        $username = (string) ($me['username'] ?? '');

        return new ChannelProfile(
            externalId: (string) ($me['id'] ?? $username),
            name: (string) ($me['business_name'] ?? '') ?: $username,
            handle: $username !== '' ? "@{$username}" : null,
            avatarUrl: $me['profile_image'] ?? null,
            profileUrl: $username !== '' ? "https://www.pinterest.com/{$username}/" : null,
            metadata: ['account_type' => $me['account_type'] ?? null],
        );
    }

    /**
     * image | carousel | video.
     *
     * @param  list<PublishMedia>  $media
     *
     * @throws InvalidInput
     */
    private static function kind(array $media): string
    {
        $megabytes = fn (int $bytes) => intdiv($bytes, 1_048_576);

        if ($media === []) {
            throw new InvalidInput('A Pin needs an image or a video.', 'media', 'media_required');
        }

        $videos = array_filter($media, fn (PublishMedia $file) => $file->isVideo());

        if ($videos !== []) {
            $video = $media[0];

            if (count($media) > 1) {
                throw new InvalidInput('A video Pin holds one video and nothing else.', 'media', 'media_mix_not_supported');
            }

            if (! in_array($video->mimeType, self::VIDEO_TYPES, true)) {
                throw new InvalidInput('Pinterest accepts MP4, MOV and M4V video.', 'media', 'media_type_not_supported');
            }

            if ($video->sizeBytes !== null && $video->sizeBytes > self::MAX_VIDEO_BYTES) {
                throw new InvalidInput('This video is too large for Pinterest (the limit is '.$megabytes(self::MAX_VIDEO_BYTES).' MB).', 'media', 'media_too_large');
            }

            if ($video->durationMs !== null && ($video->durationMs < self::MIN_VIDEO_MS || $video->durationMs > self::MAX_VIDEO_MS)) {
                throw new InvalidInput('Pinterest accepts video between 4 seconds and 15 minutes long.', 'media', 'media_too_long');
            }

            return 'video';
        }

        if (count($media) > self::MAX_IMAGES) {
            throw new InvalidInput('A Pin can hold at most '.self::MAX_IMAGES.' images.', 'media', 'too_many_media');
        }

        foreach ($media as $image) {
            if (! in_array($image->mimeType, self::IMAGE_TYPES, true)) {
                throw new InvalidInput('Pinterest accepts JPEG, PNG, WebP, GIF, BMP and TIFF images, and MP4, MOV or M4V video.', 'media', 'media_type_not_supported');
            }

            if ($image->sizeBytes !== null && $image->sizeBytes > self::MAX_IMAGE_BYTES) {
                throw new InvalidInput('This image is too large for Pinterest (the limit is '.$megabytes(self::MAX_IMAGE_BYTES).' MB).', 'media', 'media_too_large');
            }
        }

        return count($media) === 1 ? 'image' : 'carousel';
    }

    /**
     * The target's options, checked. The board is required.
     *
     * @return array{board_id: string, board_section_id: string|null, title: string|null, link: string|null, alt_text: string|null, cover_image_key_frame_time: int}
     *
     * @throws InvalidInput
     */
    private static function options(PublishRequest $request): array
    {
        $text = function (string $name, int $max, string $what) use ($request): ?string {
            $value = $request->options[$name] ?? null;

            if ($value === null || $value === '') {
                return null;
            }

            if (! is_scalar($value) || mb_strlen((string) $value) > $max) {
                throw new InvalidInput("The {$what} can be at most {$max} characters on Pinterest.", "options.{$name}", 'option_invalid');
            }

            return (string) $value;
        };

        $board = $request->options['board_id'] ?? null;

        if (! is_scalar($board) || (string) $board === '') {
            throw new InvalidInput('Pick the board this Pin goes to.', 'options.board_id', 'option_required');
        }

        if (! preg_match('/^[\w-]{1,64}$/', (string) $board)) {
            throw new InvalidInput('That is not a Pinterest board. Pick one from the list.', 'options.board_id', 'option_invalid');
        }

        $link = $text('link', self::MAX_LINK, 'link');

        if ($link !== null && ! preg_match('~^https?://[^\s]+$~i', $link)) {
            throw new InvalidInput('The link must be a full address that starts with http:// or https://.', 'options.link', 'option_invalid');
        }

        $cover = $request->options['cover_image_key_frame_time'] ?? null;

        if ($cover !== null && $cover !== '' && (! is_numeric($cover) || $cover < 0)) {
            throw new InvalidInput('The video cover is a number of seconds into the video.', 'options.cover_image_key_frame_time', 'option_invalid');
        }

        return [
            'board_id' => (string) $board,
            'board_section_id' => $text('board_section_id', 64, 'section'),
            'title' => $text('title', self::MAX_TITLE, 'title'),
            'link' => $link,
            'alt_text' => $text('alt_text', self::MAX_ALT_TEXT, 'alt text'),
            'cover_image_key_frame_time' => is_numeric($cover) ? (int) $cover : 1,
        ];
    }

    /**
     * Register a video, then send the file to the address Pinterest gives,
     * as a stream: the file is never held in memory.
     */
    private function uploadVideo(PublishMedia $media, ChannelContext $ctx): StepResult
    {
        $url = self::API.'/media';
        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, ['media_type' => 'video']));

        $mediaId = $response->json('media_id');
        $uploadUrl = $response->json('upload_url');

        if ($response->failed() || ! is_scalar($mediaId) || ! is_string($uploadUrl)) {
            throw $this->failure($response);
        }

        $stream = MediaBytes::stream($media);

        try {
            // The storage service wants the form fields first and the file last, and no token.
            $upload = PlatformHttp::send($this->label(), fn () => $this->http($uploadUrl)
                ->timeout(900)
                ->attach('file', $stream, 'video', ['Content-Type' => $media->mimeType])
                ->post($uploadUrl, array_map('strval', (array) $response->json('upload_parameters', []))));
        } catch (Throwable $e) {
            // After a request the HTTP client owns the stream and closes it; before one, nobody does.
            if (is_resource($stream)) {
                fclose($stream);
            }

            throw $e;
        }

        if ($upload->failed()) {
            // A refused signature means the upload address ran out: registering again gives a new one.
            throw $upload->serverError() || $upload->status() === 403
                ? new TransientError('Pinterest did not take the video upload. It will be tried again.', $upload->status())
                : new PermanentError("Pinterest rejected the video upload (HTTP {$upload->status()}).", 'media_rejected', $upload->status());
        }

        return StepResult::done(['media_id' => (string) $mediaId]);
    }

    private function awaitVideo(Checkpoint $done, ChannelContext $ctx): StepResult
    {
        $mediaId = (string) ($done->get('media:0:upload')['media_id']
            ?? throw new PermanentError('The video was not uploaded to Pinterest. Try again.', 'media_rejected'));

        $url = self::API.'/media/'.rawurlencode($mediaId);
        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->get($url));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return match ($response->json('status')) {
            'succeeded' => StepResult::done(['media_id' => $mediaId]),
            'failed' => throw new PermanentError('Pinterest could not process the video. Try another file.', 'media_rejected'),
            default => StepResult::wait(self::POLL_SECONDS),
        };
    }

    private function createPin(PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $options = self::options($request);
        $kind = self::kind($request->media);
        $media = $request->media;
        $alt = $options['alt_text'] ?? (trim((string) $media[0]->altText) !== '' ? mb_substr(trim((string) $media[0]->altText), 0, self::MAX_ALT_TEXT) : null);

        $source = match ($kind) {
            'video' => [
                'source_type' => 'video_id',
                'media_id' => (string) ($done->get('media:0:ready')['media_id']
                    ?? throw new PermanentError('The video was not uploaded to Pinterest. Try again.', 'media_rejected')),
                'cover_image_key_frame_time' => $options['cover_image_key_frame_time'],
            ],
            'image' => self::imageSource($media[0]),
            default => self::carouselSource($media, $options),
        };

        $url = self::API.'/pins';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->timeout(120)->post($url, array_filter([
            'board_id' => $options['board_id'],
            'board_section_id' => $options['board_section_id'],
            'title' => $options['title'],
            'description' => trim($request->text) === '' ? null : $request->text,
            'link' => $options['link'],
            'alt_text' => $alt,
            'media_source' => $source,
        ], fn ($value) => $value !== null)));

        $id = $response->json('id');

        if ($response->failed() || ! is_scalar($id) || (string) $id === '') {
            throw $this->failure($response);
        }

        return self::published((string) $id);
    }

    /**
     * @return array<string, mixed>
     */
    private static function imageSource(PublishMedia $image): array
    {
        if (self::inline($image)) {
            return ['source_type' => 'image_base64', 'content_type' => $image->mimeType, 'data' => base64_encode($image->contents())];
        }

        return ['source_type' => 'image_url', 'url' => $image->url];
    }

    /**
     * A carousel is all inline or all by address; Pinterest does not mix.
     *
     * @param  list<PublishMedia>  $images
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private static function carouselSource(array $images, array $options): array
    {
        $inline = array_filter($images, fn (PublishMedia $image) => ! self::inline($image)) === [];

        return [
            'source_type' => $inline ? 'multiple_image_base64' : 'multiple_image_urls',
            'items' => array_map(fn (PublishMedia $image) => array_filter([
                ...($inline
                    ? ['content_type' => $image->mimeType, 'data' => base64_encode($image->contents())]
                    : ['url' => $image->url]),
                'title' => $options['title'] ?? null,
                'description' => trim((string) $image->altText) === '' ? null : mb_substr(trim((string) $image->altText), 0, self::MAX_ALT_TEXT),
                'link' => $options['link'] ?? null,
            ], fn ($value) => $value !== null), $images),
        ];
    }

    private static function inline(PublishMedia $image): bool
    {
        return in_array($image->mimeType, self::INLINE_IMAGE_TYPES, true)
            && ($image->sizeBytes === null || $image->sizeBytes <= self::MAX_INLINE_IMAGE_BYTES);
    }

    private static function published(string $id): StepResult
    {
        return StepResult::published($id, "https://www.pinterest.com/pin/{$id}/", ['id' => $id]);
    }

    /**
     * Every item of a listing, following Pinterest's bookmarks.
     *
     * @return list<array<string, mixed>>
     */
    private function pages(string $url, ChannelContext $ctx): array
    {
        $items = [];
        $bookmark = null;

        for ($page = 0; $page < 20; $page++) {
            $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->get($url, array_filter(['page_size' => 250, 'bookmark' => $bookmark])));

            if ($response->failed()) {
                throw $this->failure($response);
            }

            foreach ((array) $response->json('items', []) as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }

            $bookmark = $response->json('bookmark');

            if (! is_string($bookmark) || $bookmark === '') {
                break;
            }
        }

        return $items;
    }

    private function api(string $url, ChannelContext $ctx): PendingRequest
    {
        return $this->http($url)->withToken($this->accessToken($ctx));
    }

    private function failure(Response $response): ConnectorException
    {
        $status = $response->status();
        $code = (int) $response->json('code', 0);
        $message = (string) $response->json('message', '');

        // 2 = authentication failed, 3 = authorization failed for this token.
        if ($status === 401 || $code === 2) {
            return new AuthExpired('Pinterest access expired or was revoked. Reconnect the channel.', 'token_revoked', $status);
        }

        if ($status === 429) {
            $reset = $response->header('x-ratelimit-reset');

            return new RateLimited('Pinterest is limiting requests for this account. The post will be tried again.',
                ctype_digit($reset) && (int) $reset > 0 ? (int) $reset : PlatformHttp::retryAfter($response));
        }

        if ($status === 404) {
            return new PermanentError('Pinterest could not find the board (or the Pin). Pick the board again.', 'destination_not_found', 404);
        }

        if ($status === 403) {
            return new PermanentError('Pinterest did not allow this'.($message !== '' ? ': '.PlatformHttp::clip($message) : '').'.', 'account_restricted', 403);
        }

        return PlatformHttp::failure($this->label(), $response, $message);
    }
}
