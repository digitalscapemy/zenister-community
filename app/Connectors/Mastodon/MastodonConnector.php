<?php

namespace App\Connectors\Mastodon;

use App\Connectors\Contracts\InboxSource;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Contracts\RegistersInstanceApps;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Manifest\ConnectField;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Manifest\PostType;
use App\Connectors\OAuth\OAuth2Connector;
use App\Connectors\Runtime\AppCredentials;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectAttempt;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PlatformHttp;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepPlan;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Flows\Contracts\CommentsOnPosts;
use App\Support\SafeHttp;
use App\Support\UnsafeUrlException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Mastodon, on any server. There is no central developer app: one is
 * registered on each server the first time someone connects to it, and kept
 * in `connector_apps` with that server as `instance_host`.
 *
 * Works today: connect (OAuth 2 + PKCE per server), profile and health,
 * disconnect (token revoke), text posts with a stable idempotency key, up
 * to four images per post (with alt text; waits while the server processes
 * them), and threads. Video is not built yet.
 * Tokens do not expire, so there is nothing to refresh.
 */
final class MastodonConnector extends OAuth2Connector implements CommentsOnPosts, InboxSource, Publisher, RegistersInstanceApps
{
    /** The first comment under a published post (CommentsOnPosts). */
    use MastodonComments;

    /** Inbox (InboxSource): replies, mentions and private mentions. */
    use MastodonInbox;

    public const DEFAULT_MAX_CHARACTERS = 500;

    private const MAX_IMAGES = 4;

    /** Mastodon's default image limit; a server may allow less and then refuses the upload itself. */
    private const MAX_IMAGE_BYTES = 16 * 1024 * 1024;

    private const IMAGE_EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** Longest media description (alt text) a server accepts. */
    private const MAX_DESCRIPTION = 1500;

    /** How long to wait before asking again whether a file is processed. */
    private const MEDIA_POLL_SECONDS = 3;

    protected bool $pkce = true;

    protected function platform(): string
    {
        return 'mastodon';
    }

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->definition(),
            connectFields: [
                new ConnectField('instance', 'Your server', placeholder: 'mastodon.social',
                    help: 'The server your account is on. You can also paste your full handle, like @you@mastodon.social.'),
            ],
            postTypes: [
                new PostType('feed', 'Post', textMax: self::DEFAULT_MAX_CHARACTERS, textRequired: true, mediaMax: self::MAX_IMAGES),
            ],
            features: ['firstComment' => true, 'thread' => true, 'deletePost' => true, 'nativeIdempotency' => true],
            connectHelp: 'Mastodon runs on many servers. Tell us yours and you will sign in there.',
            inbox: $this->inboxManifest(),
        );
    }

    public function inputRules(): array
    {
        return ['instance' => ['required', 'string', 'max:255']];
    }

    public function instanceHost(array $input): string
    {
        $value = strtolower(trim((string) ($input['instance'] ?? '')));

        // "@you@server" or "you@server" -> "server"
        if (str_contains($value, '@') && ! str_contains($value, '/')) {
            $value = (string) last(explode('@', $value));
        }

        $value = (string) preg_replace('~^https?://~', '', $value);
        $host = rtrim((string) strtok($value, '/'), '.');

        try {
            return SafeHttp::inspect("https://{$host}")['host'];
        } catch (UnsafeUrlException $e) {
            throw new InvalidInput(
                $host === '' ? 'Enter your Mastodon server, like mastodon.social.' : $e->getMessage(),
                'instance',
                'unsafe_url',
                $e,
            );
        }
    }

    public function registerApp(string $host, string $redirectUri, AppCredentials $defaults, array $scopes): array
    {
        $url = "https://{$host}/api/v1/apps";

        $response = PlatformHttp::send($host, fn () => PlatformHttp::userHost($url, 'instance')->post($url, array_filter([
            'client_name' => $defaults->get('app_name', 'Zenister'),
            'redirect_uris' => $redirectUri,
            'scopes' => implode(' ', $scopes),
            'website' => $defaults->get('website'),
        ])));

        if ($response->failed() || ! is_string($response->json('client_id')) || ! is_string($response->json('client_secret'))) {
            throw new InvalidInput("{$host} does not look like a Mastodon server, or it is not accepting new apps right now.", 'instance', 'not_mastodon');
        }

        return [
            'client_id' => (string) $response->json('client_id'),
            'client_secret' => (string) $response->json('client_secret'),
            'redirect_uri' => $redirectUri,
            'scopes' => implode(' ', $scopes),
        ];
    }

    public function refresh(ChannelContext $ctx): TokenSet
    {
        throw new NotImplementedYet('Mastodon', 'refreshing a token (Mastodon tokens do not expire)');
    }

    public function revoke(ChannelContext $ctx): void
    {
        $url = $this->base($ctx->app).'/oauth/revoke';

        PlatformHttp::send($this->label(), fn () => $this->http($url)->asForm()->post($url, [
            'client_id' => $ctx->app->require('client_id'),
            'client_secret' => $ctx->app->require('client_secret'),
            'token' => $this->accessToken($ctx),
        ]));
    }

    public function channelLimits(ChannelContext $ctx): array
    {
        return ['text_max' => (int) $ctx->meta('max_characters', self::DEFAULT_MAX_CHARACTERS)];
    }

    public function plan(PublishRequest $request): StepPlan
    {
        $steps = [];

        foreach (self::parts($request) as $part => $content) {
            self::assertPublishable($content['media']);

            foreach (array_keys($content['media']) as $position) {
                // Uploading twice only leaves an unattached file behind, which the server removes.
                $steps[] = new Step(self::mediaKey($part, $position, 'upload'), repeatable: true, payload: ['part' => $part, 'media' => $position]);
                // The server may still be processing the file: a status can only use it once it is done.
                $steps[] = new Step(self::mediaKey($part, $position, 'ready'), repeatable: true, payload: ['part' => $part, 'media' => $position, 'ready' => true]);
            }

            // Repeatable: the server drops a second request with the same Idempotency-Key.
            $steps[] = new Step(self::statusKey($part), repeatable: true, payload: ['part' => $part]);
        }

        return new StepPlan(...$steps);
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $parts = self::parts($request);
        $part = (int) ($step->payload['part'] ?? 0);

        if (! isset($parts[$part])) {
            throw new NotImplementedYet('Mastodon', "the publishing step [{$step->key}]");
        }

        if (isset($step->payload['media'])) {
            $position = (int) $step->payload['media'];
            $media = $parts[$part]['media'][$position] ?? throw new NotImplementedYet('Mastodon', "the publishing step [{$step->key}]");

            return ($step->payload['ready'] ?? false) === true
                ? $this->awaitMedia($done->get(self::mediaKey($part, $position, 'upload')), $ctx)
                : $this->uploadMedia($media, $ctx);
        }

        if ($step->key !== self::statusKey($part)) {
            throw new NotImplementedYet('Mastodon', "the publishing step [{$step->key}]");
        }

        $text = $parts[$part]['text'];
        $mediaIds = [];

        foreach (array_keys($parts[$part]['media']) as $position) {
            $mediaIds[] = (string) ($done->get(self::mediaKey($part, $position, 'ready'))['id']
                ?? throw new PermanentError('A media file was not uploaded to Mastodon. Try again.', 'media_rejected'));
        }

        $replyTo = null;

        // A thread: every part replies to the one before it.
        if ($part > 0) {
            $replyTo = $done->get(self::statusKey($part - 1))['id']
                ?? throw new PermanentError('The earlier part of this thread was not published. Try again.', 'platform_rejected');
        }

        $url = $this->base($ctx->app).'/api/v1/statuses';

        // Built from the target, never random: a retry must hit the same key.
        // The media ids are part of it: an edit that only swaps the image is a different status.
        $media = implode(',', $mediaIds);
        $key = $part === 0
            ? hash('sha256', $request->idempotencyKey.'|'.$text.'|'.$media)
            : hash('sha256', $request->idempotencyKey.'|'.$step->key.'|'.$text.'|'.$media);

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($this->accessToken($ctx))
            ->withHeaders(['Idempotency-Key' => $key])
            ->post($url, array_filter([
                'status' => $text,
                'media_ids' => $mediaIds === [] ? null : $mediaIds,
                'in_reply_to_id' => $replyTo,
                'visibility' => $request->options['visibility'] ?? null,
                'spoiler_text' => $request->options['spoiler_text'] ?? null,
                'language' => $request->options['language'] ?? null,
            ], fn ($value) => $value !== null && $value !== '')));

        if ($response->failed() || $response->json('id') === null) {
            throw $this->failure($response);
        }

        $data = ['id' => (string) $response->json('id'), 'url' => $response->json('url')];

        if ($part < count($parts) - 1) {
            return StepResult::done($data);
        }

        // The target is the first post of the thread.
        $root = $part === 0 ? $data : [...$data, ...$done->get(self::statusKey(0))];

        return StepResult::published((string) $root['id'], $root['url'] ?? null, $data);
    }

    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        // Every step is repeatable (idempotency key), so there is nothing to reconcile.
        return null;
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        $url = $this->base($ctx->app).'/api/v1/statuses/'.rawurlencode($externalId);

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->withToken($this->accessToken($ctx))->delete($url));

        if ($response->failed() && $response->status() !== 404) {
            throw $this->failure($response);
        }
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

    private static function statusKey(int $part): string
    {
        return $part === 0 ? 'create_status' : "thread:{$part}";
    }

    private static function mediaKey(int $part, int $position, string $what): string
    {
        return ($part === 0 ? '' : "thread:{$part}:")."media:{$position}:{$what}";
    }

    /**
     * What is published today: up to four images per post. Said while
     * planning, so it is caught before scheduling.
     *
     * @param  list<PublishMedia>  $media
     */
    private static function assertPublishable(array $media): void
    {
        if (count($media) > self::MAX_IMAGES) {
            throw new InvalidInput('Mastodon allows at most '.self::MAX_IMAGES.' images per post.', 'media', 'too_many_media');
        }

        foreach ($media as $file) {
            if ($file->isVideo()) {
                throw new NotImplementedYet('Mastodon', 'publishing video');
            }

            if (! in_array($file->mimeType, self::IMAGE_TYPES, true)) {
                throw new InvalidInput('Mastodon accepts JPEG, PNG, GIF and WebP images.', 'media', 'media_type_not_supported');
            }

            if ($file->sizeBytes !== null && $file->sizeBytes > self::MAX_IMAGE_BYTES) {
                throw new InvalidInput('Mastodon accepts images up to 16 MB. Use a smaller image.', 'media', 'media_too_large');
            }
        }
    }

    /**
     * `POST /api/v2/media`: 200 = ready, 202 = accepted and still processing.
     */
    private function uploadMedia(PublishMedia $media, ChannelContext $ctx): StepResult
    {
        $bytes = $media->contents();
        $url = $this->base($ctx->app).'/api/v2/media';
        $extension = self::IMAGE_EXTENSIONS[$media->mimeType] ?? 'bin';

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($this->accessToken($ctx))
            ->attach('file', $bytes, "upload.{$extension}", ['Content-Type' => $media->mimeType])
            ->post($url, array_filter(['description' => $media->altText === null ? null : mb_substr($media->altText, 0, self::MAX_DESCRIPTION)])));

        if ($response->failed() || $response->json('id') === null) {
            throw $this->failure($response);
        }

        return StepResult::done(['id' => (string) $response->json('id'), 'ready' => $response->status() !== 202]);
    }

    /**
     * `GET /api/v1/media/:id`: 206 while the server is processing, 200 once
     * the file can be attached.
     *
     * @param  array<string, mixed>  $upload
     */
    private function awaitMedia(array $upload, ChannelContext $ctx): StepResult
    {
        $id = $upload['id'] ?? throw new PermanentError('A media file was not uploaded to Mastodon. Try again.', 'media_rejected');

        if (($upload['ready'] ?? false) === true) {
            return StepResult::done(['id' => (string) $id]);
        }

        $url = $this->base($ctx->app).'/api/v1/media/'.rawurlencode((string) $id);

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->withToken($this->accessToken($ctx))->get($url));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return $response->status() === 206
            ? StepResult::wait(self::MEDIA_POLL_SECONDS)
            : StepResult::done(['id' => (string) $id]);
    }

    protected function authorizeUrl(AppCredentials $app): string
    {
        return $this->base($app).'/oauth/authorize';
    }

    protected function tokenUrl(AppCredentials $app): string
    {
        return $this->base($app).'/oauth/token';
    }

    protected function authorizeParams(ConnectAttempt $attempt): array
    {
        // Always show the server's sign-in, so the person can pick the right account.
        return ['force_login' => 'true'];
    }

    /**
     * Every call goes to a server the user named: SSRF-checked and pinned.
     */
    protected function http(string $url): PendingRequest
    {
        return PlatformHttp::userHost($url, 'instance');
    }

    protected function tokenSet(array $payload, ?TokenSet $previous = null): TokenSet
    {
        // No expiry and no refresh token: valid until the person revokes it.
        return new TokenSet(accessToken: (string) $payload['access_token']);
    }

    protected function profile(string $accessToken, AppCredentials $app): ChannelProfile
    {
        $base = $this->base($app);
        $host = (string) $app->require('instance_host');
        $me = $this->getJson("{$base}/api/v1/accounts/verify_credentials", $accessToken);
        $username = (string) ($me['username'] ?? '');

        return new ChannelProfile(
            // Account IDs are only unique per server.
            externalId: ($me['id'] ?? '') !== '' ? "{$me['id']}@{$host}" : '',
            name: (string) ($me['display_name'] ?? '') ?: $username,
            handle: $username !== '' ? "@{$username}@{$host}" : null,
            avatarUrl: $me['avatar'] ?? null,
            profileUrl: $me['url'] ?? null,
            metadata: [
                'instance' => $host,
                'account_id' => (string) ($me['id'] ?? ''),
                'max_characters' => $this->maxCharacters($base),
            ],
        );
    }

    /**
     * The server's own post length (many allow more than 500).
     */
    private function maxCharacters(string $base): int
    {
        $url = "{$base}/api/v2/instance";

        try {
            $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->get($url));
        } catch (ConnectorException) {
            return self::DEFAULT_MAX_CHARACTERS;
        }

        $max = $response->json('configuration.statuses.max_characters');

        return $response->successful() && is_numeric($max) && $max > 0 ? (int) $max : self::DEFAULT_MAX_CHARACTERS;
    }

    private function base(AppCredentials $app): string
    {
        return 'https://'.$app->require('instance_host');
    }

    private function failure(Response $response): ConnectorException
    {
        if (in_array($response->status(), [401, 403], true) && str_contains(strtolower((string) $response->json('error', '')), 'token')) {
            return new AuthExpired('This Mastodon server no longer accepts the connection. Reconnect the channel.', 'token_revoked', $response->status());
        }

        return PlatformHttp::failure($this->label(), $response, (string) $response->json('error', ''));
    }
}
