<?php

namespace App\Connectors\X;

use App\Connectors\Contracts\InboxSource;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\AppCredentialsError;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Exceptions\RestartPlan;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Manifest\OptionField;
use App\Connectors\Manifest\PostType;
use App\Connectors\Manifest\WeightedText;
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
use App\Flows\Contracts\CommentsOnPosts;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * X accounts (API v2, OAuth 2.0 with PKCE, confidential client).
 *
 * Works today: connect, refresh, profile and health, revoke, text posts
 * (counted the way X counts), up to four images with alt text, one GIF or
 * one video through the chunked upload, reply-chain threads, delete.
 *
 * X refresh tokens are single use: the engine refreshes under the channel's
 * row lock, so two workers never spend the same one.
 *
 * An account connected without `media.write` still works, for text only
 * (`channelLimits()` says so and validation stops media before scheduling).
 */
final class XConnector extends OAuth2Connector implements CommentsOnPosts, InboxSource, Publisher
{
    /** The first comment under a published post (CommentsOnPosts). */
    use XComments;

    /** Inbox (InboxSource): replies, mentions and direct messages. */
    use XInbox;

    public const MAX_WEIGHTED = 280;

    /** Longest post of an account with an X subscription. */
    public const SUBSCRIBER_MAX_WEIGHTED = 25_000;

    /**
     * One APPEND segment. X documents up to 5 MB (8 MB at most), but its
     * edge has answered larger segments with 413 in practice, so 1 MB it is.
     */
    public const SEGMENT_BYTES = 1_048_576;

    /** Segments sent by one step: a crash repeats at most this much. */
    public const SEGMENTS_PER_STEP = 4;

    private const API = 'https://api.x.com/2';

    private const MAX_IMAGES = 4;

    private const MAX_IMAGE_BYTES = 5 * 1_048_576;

    private const MAX_GIF_BYTES = 15 * 1_048_576;

    /** Zenister's own ceiling; X itself takes far larger files. */
    private const MAX_VIDEO_BYTES = 512 * 1_048_576;

    /** X takes posts' video up to 20 minutes (longer for subscribers). */
    private const MAX_VIDEO_MS = 1_200_000;

    private const MAX_ALT_TEXT = 1000;

    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    private const VIDEO_TYPES = ['video/mp4', 'video/quicktime'];

    private const REPLY_SETTINGS = [
        'following' => 'Accounts you follow',
        'mentionedUsers' => 'Only accounts you mention',
        'subscribers' => 'Your subscribers',
        'verified' => 'Verified accounts',
    ];

    protected bool $pkce = true;

    protected bool $basicAuth = true;

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->definition(),
            postTypes: [
                new PostType('feed', 'Post', textMax: self::MAX_WEIGHTED, countBy: PostType::WEIGHTED, mediaMax: self::MAX_IMAGES),
            ],
            features: ['firstComment' => true, 'thread' => true, 'deletePost' => true, 'nativeIdempotency' => false],
            inbox: $this->inboxManifest(),
            options: [
                new OptionField('reply_settings', 'Who can reply', OptionField::SELECT, choices: self::REPLY_SETTINGS,
                    help: 'Leave empty to let everyone reply.'),
            ],
        );
    }

    public function channelLimits(ChannelContext $ctx): array
    {
        $limits = [];

        if (in_array($ctx->meta('subscription_type'), ['Basic', 'Premium', 'PremiumPlus'], true)) {
            $limits['text_max'] = self::SUBSCRIBER_MAX_WEIGHTED;
        }

        $scopes = (array) ($ctx->channel->scopes ?? []);

        if ($scopes !== [] && ! in_array('media.write', $scopes, true)) {
            $limits['media_max'] = 0;
            $limits['media_note'] = 'This X account was connected without the permission to upload media. Reconnect it and allow every permission to post images or video.';
        }

        return $limits;
    }

    public function plan(PublishRequest $request): StepPlan
    {
        self::replySettings($request);

        $steps = [];

        foreach (self::parts($request) as $part => $content) {
            self::assertPublishable($content['text'], $content['media']);

            foreach ($content['media'] as $position => $file) {
                $payload = ['part' => $part, 'media' => $position];

                if (! self::isChunked($file)) {
                    // Uploading twice only leaves an unused media ID behind.
                    $steps[] = new Step(self::mediaKey($part, $position, 'upload'), payload: [...$payload, 'op' => 'upload']);

                    continue;
                }

                $steps[] = new Step(self::mediaKey($part, $position, 'init'), payload: [...$payload, 'op' => 'init']);

                // Sending a segment again replaces it, so a batch can be repeated.
                for ($batch = 0; $batch < self::batches((int) $file->sizeBytes); $batch++) {
                    $steps[] = new Step(self::mediaKey($part, $position, "append:{$batch}"), payload: [...$payload, 'op' => 'append', 'batch' => $batch]);
                }

                $steps[] = new Step(self::mediaKey($part, $position, 'finalize'), payload: [...$payload, 'op' => 'finalize']);
                $steps[] = new Step(self::mediaKey($part, $position, 'status'), payload: [...$payload, 'op' => 'status']);
            }

            // Creating the post twice would post twice.
            $steps[] = new Step(self::postKey($part), repeatable: false, payload: ['part' => $part, 'op' => 'post']);
        }

        return new StepPlan(...$steps);
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $parts = self::parts($request);
        $part = (int) ($step->payload['part'] ?? 0);
        $op = (string) ($step->payload['op'] ?? '');

        if (! isset($parts[$part])) {
            throw new NotImplementedYet('X', "the publishing step [{$step->key}]");
        }

        if ($op === 'post' && $step->key === self::postKey($part)) {
            return $this->createPost($part, $parts, $request, $ctx, $done);
        }

        $position = (int) ($step->payload['media'] ?? -1);
        $media = $parts[$part]['media'][$position] ?? throw new NotImplementedYet('X', "the publishing step [{$step->key}]");
        $init = $done->get(self::mediaKey($part, $position, 'init'));

        try {
            return match ($op) {
                'upload' => $this->uploadImage($media, $ctx),
                'init' => $this->initUpload($media, $ctx),
                'append' => $this->appendSegments($media, self::uploadId($init), (int) ($step->payload['batch'] ?? 0), $ctx),
                'finalize' => $this->finalizeUpload($media, self::uploadId($init), $ctx),
                'status' => $this->uploadStatus(self::uploadId($init), $done->get(self::mediaKey($part, $position, 'finalize')), $ctx),
                default => throw new NotImplementedYet('X', "the publishing step [{$step->key}]"),
            };
        } catch (PermanentError $e) {
            // X no longer knows the upload this step continues (an unfinished one is dropped
            // after a while): a new upload has to be started for this file.
            if ($e->httpStatus === 404 && in_array($op, ['append', 'finalize', 'status'], true)) {
                throw new RestartPlan(self::mediaKey($part, $position, 'init'), 'X dropped the media upload before it was finished. Nothing was posted. Try again.', 404);
            }

            throw $e;
        }
    }

    /**
     * Did a post step that was started and never answered happen? The
     * account's own recent posts are read back: one with this text (X
     * rewrites links, so they are left out of the comparison) in the right
     * conversation, written since the step started, is ours.
     * When the app's API tier does not allow the read, nobody can tell.
     */
    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        $parts = self::parts($request);
        $part = (int) ($step->payload['part'] ?? 0);
        $startedAt = $step->payload['started_at'] ?? null;

        if (! isset($parts[$part]) || $step->key !== self::postKey($part) || ! is_string($startedAt)) {
            return null;
        }

        $parent = $part > 0 ? ($done->get(self::postKey($part - 1))['id'] ?? null) : null;

        if ($part > 0 && $parent === null) {
            return null;
        }

        $url = self::API.'/users/'.rawurlencode($ctx->channel->external_id).'/tweets';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->get($url, [
            'max_results' => 20,
            'exclude' => 'retweets',
            'tweet.fields' => 'created_at,conversation_id',
            'start_time' => CarbonImmutable::parse($startedAt)->subMinutes(2)->utc()->format('Y-m-d\TH:i:s\Z'),
        ]));

        if (in_array($response->status(), [401, 429], true) || $response->serverError()) {
            throw $this->failure($response);
        }

        if ($response->failed()) {
            return null;
        }

        $wanted = self::comparable($parts[$part]['text'], ours: true);
        $root = $part > 0 ? (string) ($done->get(self::postKey(0))['id'] ?? '') : null;
        $known = array_filter(array_map(fn (array $data) => $data['id'] ?? null, $done->done));

        foreach ((array) $response->json('data', []) as $post) {
            $id = $post['id'] ?? null;
            $conversation = $post['conversation_id'] ?? null;

            // Without the conversation nobody can tell a thread part from another post.
            if (! is_string($id) || ! is_string($conversation)) {
                return null;
            }

            // The first post starts its own conversation; a part belongs to the first post's.
            if ($conversation === ($root ?? $id) && ! in_array($id, $known, true)
                && self::comparable((string) ($post['text'] ?? ''), ours: false) === $wanted) {
                return $this->postResult($part, count($parts), $id, $ctx, $done);
            }
        }

        return StepResult::absent();
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        if (! preg_match('/^\d{1,25}$/', $externalId)) {
            throw new PermanentError('That is not an X post.', 'destination_not_found');
        }

        $url = self::API.'/tweets/'.$externalId;

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->delete($url));

        if ($response->failed() && $response->status() !== 404) {
            throw $this->failure($response);
        }
    }

    public function resources(string $kind, ChannelContext $ctx, array $params = []): array
    {
        return [];
    }

    public function revoke(ChannelContext $ctx): void
    {
        $url = self::API.'/oauth2/revoke';
        $refreshToken = $ctx->tokens->refreshToken;
        $token = $refreshToken ?? $this->accessToken($ctx);

        PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->asForm()
            ->withBasicAuth($ctx->app->require('client_id'), $ctx->app->require('client_secret'))
            ->post($url, ['token' => $token, 'token_type_hint' => $refreshToken !== null ? 'refresh_token' : 'access_token']));
    }

    protected function platform(): string
    {
        return 'x';
    }

    protected function authorizeUrl(AppCredentials $app): string
    {
        return 'https://x.com/i/oauth2/authorize';
    }

    protected function tokenUrl(AppCredentials $app): string
    {
        return self::API.'/oauth2/token';
    }

    protected function profile(string $accessToken, AppCredentials $app): ChannelProfile
    {
        $url = self::API.'/users/me';

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->withToken($accessToken)->get($url, [
            'user.fields' => 'name,username,profile_image_url,verified_type,subscription_type',
        ]));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $user = (array) $response->json('data', []);
        $username = (string) ($user['username'] ?? '');

        return new ChannelProfile(
            externalId: (string) ($user['id'] ?? ''),
            name: (string) ($user['name'] ?? '') ?: $username,
            handle: $username !== '' ? "@{$username}" : null,
            avatarUrl: $user['profile_image_url'] ?? null,
            profileUrl: $username !== '' ? "https://x.com/{$username}" : null,
            metadata: [
                'subscription_type' => $user['subscription_type'] ?? null,
                'verified_type' => $user['verified_type'] ?? null,
            ],
        );
    }

    /**
     * X answers a spent or revoked refresh token with `invalid_request`,
     * not the standard `invalid_grant`.
     */
    protected function tokenFailure(Response $response, array $body, bool $connecting): ConnectorException
    {
        if (! $connecting && $response->status() === 400 && ($body['error'] ?? null) === 'invalid_request') {
            return new AuthExpired('X access expired or was revoked. Reconnect the channel.', 'token_revoked', 400);
        }

        return parent::tokenFailure($response, $body, $connecting);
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

    private static function postKey(int $part): string
    {
        return $part === 0 ? 'create_post' : "thread:{$part}";
    }

    private static function mediaKey(int $part, int $position, string $what): string
    {
        return ($part === 0 ? '' : "thread:{$part}:")."media:{$position}:{$what}";
    }

    /**
     * GIFs and videos go through the chunked upload; other images in one request.
     */
    private static function isChunked(PublishMedia $media): bool
    {
        return $media->isVideo() || $media->mimeType === 'image/gif';
    }

    private static function batches(int $bytes): int
    {
        return max(1, (int) ceil($bytes / (self::SEGMENT_BYTES * self::SEGMENTS_PER_STEP)));
    }

    /**
     * @throws InvalidInput
     */
    private static function replySettings(PublishRequest $request): ?string
    {
        $value = $request->options['reply_settings'] ?? null;

        if ($value === null || $value === '' || $value === 'everyone') {
            return null;
        }

        if (! is_string($value) || ! isset(self::REPLY_SETTINGS[$value])) {
            throw new InvalidInput('Pick who can reply from the list.', 'options.reply_settings', 'option_invalid');
        }

        return $value;
    }

    /**
     * What one X post takes: text or media; up to four images, or one GIF,
     * or one video. Said while planning, so it is caught before scheduling.
     *
     * @param  list<PublishMedia>  $media
     */
    private static function assertPublishable(string $text, array $media): void
    {
        if (trim($text) === '' && $media === []) {
            throw new InvalidInput('An X post needs text or media.', 'text', 'text_required');
        }

        if (count($media) > self::MAX_IMAGES) {
            throw new InvalidInput('X allows at most '.self::MAX_IMAGES.' images per post.', 'media', 'too_many_media');
        }

        foreach ($media as $file) {
            $megabytes = fn (int $bytes) => intdiv($bytes, 1_048_576);

            if (self::isChunked($file) && count($media) > 1) {
                throw new InvalidInput('On X a video or a GIF must be the only media of a post.', 'media', 'media_mix_not_supported');
            }

            if ($file->isVideo()) {
                if (! in_array($file->mimeType, self::VIDEO_TYPES, true)) {
                    throw new InvalidInput('X accepts MP4 and MOV video.', 'media', 'media_type_not_supported');
                }

                if ($file->durationMs !== null && $file->durationMs > self::MAX_VIDEO_MS) {
                    throw new InvalidInput('X accepts video up to 20 minutes long.', 'media', 'media_too_long');
                }
            } elseif ($file->mimeType !== 'image/gif' && ! in_array($file->mimeType, self::IMAGE_TYPES, true)) {
                throw new InvalidInput('X accepts JPEG, PNG, WebP and GIF images, and MP4 or MOV video.', 'media', 'media_type_not_supported');
            }

            $limit = match (true) {
                $file->isVideo() => self::MAX_VIDEO_BYTES,
                $file->mimeType === 'image/gif' => self::MAX_GIF_BYTES,
                default => self::MAX_IMAGE_BYTES,
            };

            if ($file->sizeBytes !== null && $file->sizeBytes > $limit) {
                throw new InvalidInput('This file is too large for X (the limit is '.$megabytes($limit).' MB).', 'media', 'media_too_large');
            }

            if (self::isChunked($file) && ($file->sizeBytes === null || $file->sizeBytes <= 0)) {
                throw new InvalidInput('The size of this file is unknown. Upload it to the media library again.', 'media', 'media_not_ready');
            }
        }
    }

    private function uploadImage(PublishMedia $media, ChannelContext $ctx): StepResult
    {
        $bytes = $media->contents();

        if (strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw new PermanentError('X accepts images up to 5 MB. Use a smaller image.', 'media_rejected');
        }

        $url = self::API.'/media/upload';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)
            ->timeout(60)
            ->attach('media', $bytes, 'image', ['Content-Type' => $media->mimeType])
            ->post($url, ['media_category' => 'tweet_image']));

        $id = $response->json('data.id');

        if ($response->failed() || ! is_string($id) || $id === '') {
            throw $this->failure($response, media: true);
        }

        return StepResult::done(['id' => $id, 'alt' => $this->describe($id, $media, $ctx)]);
    }

    private function initUpload(PublishMedia $media, ChannelContext $ctx): StepResult
    {
        $url = self::API.'/media/upload/initialize';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, [
            'media_type' => $media->mimeType,
            'total_bytes' => (int) $media->sizeBytes,
            'media_category' => $media->isVideo() ? 'tweet_video' : 'tweet_gif',
        ]));

        $id = $response->json('data.id');

        if ($response->failed() || ! is_string($id) || $id === '') {
            throw $this->failure($response, media: true);
        }

        return StepResult::done(['id' => $id]);
    }

    /**
     * One batch of segments, each read from storage on its own.
     */
    private function appendSegments(PublishMedia $media, string $id, int $batch, ChannelContext $ctx): StepResult
    {
        $total = (int) ceil((int) $media->sizeBytes / self::SEGMENT_BYTES);
        $first = $batch * self::SEGMENTS_PER_STEP;
        $last = min($total, $first + self::SEGMENTS_PER_STEP) - 1;
        $url = self::API.'/media/upload/'.rawurlencode($id).'/append';

        for ($segment = $first; $segment <= $last; $segment++) {
            $bytes = $media->bytes($segment * self::SEGMENT_BYTES, self::SEGMENT_BYTES);

            $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)
                ->timeout(120)
                ->attach('media', $bytes, 'segment', ['Content-Type' => 'application/octet-stream'])
                ->post($url, ['segment_index' => (string) $segment]));

            if ($response->failed()) {
                throw $this->failure($response, media: true);
            }
        }

        return StepResult::done(['segments' => [$first, $last]]);
    }

    private function finalizeUpload(PublishMedia $media, string $id, ChannelContext $ctx): StepResult
    {
        $url = self::API.'/media/upload/'.rawurlencode($id).'/finalize';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url));

        if ($response->failed()) {
            throw $this->failure($response, media: true);
        }

        return StepResult::done([
            'state' => $response->json('data.processing_info.state'),
            'check_after_secs' => $response->json('data.processing_info.check_after_secs'),
            'finalized_at' => now()->timestamp,
            'alt' => $media->isVideo() ? false : $this->describe($id, $media, $ctx),
        ]);
    }

    /**
     * X processes video and GIFs after the upload: a post can only use the
     * media once that is done.
     *
     * @param  array<string, mixed>  $finalized
     */
    private function uploadStatus(string $id, array $finalized, ChannelContext $ctx): StepResult
    {
        $known = $finalized['state'] ?? null;

        // No processing info on finalize = usable right away.
        if ($known === null || $known === 'succeeded') {
            return StepResult::done(['id' => $id]);
        }

        // Finalize already said it is still working: wait as told before the first STATUS call.
        if (in_array($known, ['pending', 'in_progress'], true) && isset($finalized['finalized_at'])) {
            $due = (int) $finalized['finalized_at'] + min(60, max(1, (int) ($finalized['check_after_secs'] ?? 5)));

            if ($due > now()->timestamp) {
                return StepResult::wait(min(60, max(1, $due - now()->getTimestamp())));
            }
        }

        $url = self::API.'/media/upload';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->get($url, ['command' => 'STATUS', 'media_id' => $id]));

        if ($response->failed()) {
            throw $this->failure($response, media: true);
        }

        $info = (array) $response->json('data.processing_info', []);
        $state = $info['state'] ?? 'succeeded';

        if ($state === 'failed') {
            $why = PlatformHttp::clip((string) ($info['error']['message'] ?? ''));

            throw new PermanentError('X could not process the media'.($why !== '' ? ": {$why}" : '').'.', 'media_rejected');
        }

        return $state === 'succeeded'
            ? StepResult::done(['id' => $id])
            : StepResult::wait(min(60, max(1, (int) ($info['check_after_secs'] ?? 5))));
    }

    /**
     * Alt text. Best effort: the file is already uploaded, and a refused
     * description must not cost the post. Answers whether it was set.
     */
    private function describe(string $id, PublishMedia $media, ChannelContext $ctx): bool
    {
        $alt = trim((string) $media->altText);

        if ($alt === '') {
            return false;
        }

        $url = self::API.'/media/metadata';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, [
            'id' => $id,
            'metadata' => ['alt_text' => ['text' => mb_substr($alt, 0, self::MAX_ALT_TEXT)]],
        ]));

        if (in_array($response->status(), [401, 429], true)) {
            throw $this->failure($response);
        }

        return $response->successful();
    }

    /**
     * @param  list<array{text: string, media: list<PublishMedia>}>  $parts
     */
    private function createPost(int $part, array $parts, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $body = [];

        if (trim($parts[$part]['text']) !== '') {
            $body['text'] = $parts[$part]['text'];
        }

        $mediaIds = [];

        foreach ($parts[$part]['media'] as $position => $media) {
            $uploaded = $done->get(self::mediaKey($part, $position, self::isChunked($media) ? 'init' : 'upload'));

            $mediaIds[] = (string) ($uploaded['id'] ?? throw new PermanentError('A media file was not uploaded to X. Try again.', 'media_rejected'));
        }

        if ($mediaIds !== []) {
            $body['media'] = ['media_ids' => $mediaIds];
        }

        // A thread: every part replies to the one before it.
        if ($part > 0) {
            $parent = $done->get(self::postKey($part - 1))['id']
                ?? throw new PermanentError('The earlier part of this thread was not published. Try again.', 'platform_rejected');

            $body['reply'] = ['in_reply_to_tweet_id' => (string) $parent];
        }

        if (($replySettings = self::replySettings($request)) !== null) {
            $body['reply_settings'] = $replySettings;
        }

        $url = self::API.'/tweets';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, $body));

        $id = $response->json('data.id');

        if ($response->failed() || ! is_string($id) || $id === '') {
            throw $this->failure($response);
        }

        return $this->postResult($part, count($parts), $id, $ctx, $done);
    }

    /**
     * The result of a post step: the last part of the plan publishes the
     * target (as the first post of the thread), the others are checkpoints.
     */
    private function postResult(int $part, int $count, string $id, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        if ($part < $count - 1) {
            return StepResult::done(['id' => $id]);
        }

        $root = $part === 0 ? $id : (string) ($done->get(self::postKey(0))['id'] ?? $id);
        $username = ltrim((string) $ctx->channel->handle, '@');

        return StepResult::published(
            $root,
            $username !== '' ? "https://x.com/{$username}/status/{$root}" : "https://x.com/i/web/status/{$root}",
            ['id' => $id],
        );
    }

    /**
     * A text reduced to what survives X: links (which become t.co
     * addresses, with one more added for media) and spacing are left out.
     */
    private static function comparable(string $text, bool $ours): string
    {
        if ($ours) {
            foreach (array_reverse(WeightedText::urls($text)) as [$start, $length]) {
                $text = substr_replace($text, ' ', $start, $length);
            }
        } else {
            $text = preg_replace('~https://t\.co/\w+~', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5)) ?? $text;
        }

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /**
     * @param  array<string, mixed>  $init
     */
    private static function uploadId(array $init): string
    {
        return (string) ($init['id'] ?? throw new PermanentError('The upload to X was not started. Try again.', 'media_rejected'));
    }

    private function api(string $url, ChannelContext $ctx): PendingRequest
    {
        return $this->http($url)->withToken($this->accessToken($ctx));
    }

    /**
     * An X error as a typed failure. The API tier of Zenister's own app
     * running out is not the channel's fault: the post waits instead.
     */
    private function failure(Response $response, bool $media = false): ConnectorException
    {
        $status = $response->status();
        $body = (array) ($response->json() ?? []);
        $detail = (string) ($body['detail'] ?? $body['errors'][0]['message'] ?? $body['errors'][0]['detail'] ?? $body['title'] ?? '');
        $kind = implode(' ', array_filter([$body['title'] ?? null, $body['reason'] ?? null, $body['type'] ?? null], 'is_string'));

        if ($status === 429) {
            return new RateLimited('X is limiting requests for this account. The post will be tried again.', self::retryAfter($response));
        }

        if ($status === 402 || preg_match('/CreditsDepleted|client-not-enrolled|usage-capped|UsageCapExceeded/i', $kind)) {
            return new AppCredentialsError("Zenister's X API plan does not allow this right now (plan limit or credits used up). An administrator has to look at the X connector.", $status);
        }

        if ($status === 403 && stripos($detail, 'duplicate') !== false) {
            return new PermanentError('X does not allow posting the same text twice. Change the text and try again.', 'duplicate_content', 403);
        }

        if ($status === 413) {
            return new PermanentError('X rejected the media upload as too large.', 'media_rejected', 413);
        }

        if ($status === 403) {
            return new PermanentError('X did not allow this'.($detail !== '' ? ': '.PlatformHttp::clip($detail) : '').'.', 'account_restricted', 403);
        }

        if ($media && $status >= 400 && $status < 500 && $status !== 401) {
            return new PermanentError('X rejected the media'.($detail !== '' ? ': '.PlatformHttp::clip($detail) : '').'.', 'media_rejected', $status);
        }

        return PlatformHttp::failure($this->label(), $response, $detail);
    }

    /**
     * Seconds until X lets the account post again. The window that is used
     * up decides: the 15 minute rate limit, or the account's or the app's
     * daily cap (all given as Unix times in the headers).
     */
    private static function retryAfter(Response $response): ?int
    {
        $resets = [];

        foreach (['x-user-limit-24hour', 'x-app-limit-24hour', 'x-rate-limit'] as $prefix) {
            $reset = $response->header("{$prefix}-reset");

            if ($response->header("{$prefix}-remaining") === '0' && ctype_digit($reset)) {
                $resets[] = (int) $reset;
            }
        }

        if ($resets === [] && ctype_digit($reset = $response->header('x-rate-limit-reset'))) {
            $resets[] = (int) $reset;
        }

        return $resets === []
            ? PlatformHttp::retryAfter($response)
            : max(1, max($resets) - CarbonImmutable::now()->getTimestamp());
    }
}
