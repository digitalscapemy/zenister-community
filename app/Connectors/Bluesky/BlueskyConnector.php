<?php

namespace App\Connectors\Bluesky;

use App\Connectors\ConnectorCatalog;
use App\Connectors\Contracts\AuthFlow;
use App\Connectors\Contracts\Connector;
use App\Connectors\Contracts\InboxSource;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Manifest\ConnectField;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Manifest\PostType;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectAttempt;
use App\Connectors\Runtime\ConnectChallenge;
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
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * Bluesky (AT Protocol). People connect with their handle and an app
 * password; Zenister keeps the session tokens, never the password.
 *
 * Works today: connect, session refresh, profile and health, disconnect,
 * text posts with clickable links, up to four images per post (JPEG, PNG,
 * WebP, 1 MB each, with alt text), and threads. Video, link cards and
 * mentions are not built yet.
 */
final class BlueskyConnector implements AuthFlow, CommentsOnPosts, Connector, InboxSource, Publisher
{
    /** The first comment under a published post (CommentsOnPosts). */
    use BlueskyComments;

    /** Inbox (InboxSource): replies and mentions. */
    use BlueskyInbox;

    public const DEFAULT_SERVICE = 'https://bsky.social';

    private const LABEL = 'Bluesky';

    private const MAX_IMAGES = 4;

    /** The largest image blob the network accepts. */
    private const MAX_IMAGE_BYTES = 1_000_000;

    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** Bluesky's own format for app passwords: four groups of four. */
    private const APP_PASSWORD = '/^[a-z0-9]{4}(-[a-z0-9]{4}){3}$/i';

    public function __construct(private ConnectorCatalog $catalog) {}

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->catalog->get('bluesky') ?? throw new \LogicException('Bluesky is missing from the catalog.'),
            connectFields: [
                new ConnectField('handle', 'Handle', placeholder: 'you.bsky.social', help: 'Your Bluesky handle, with or without the @.'),
                new ConnectField('app_password', 'App password', ConnectField::PASSWORD, placeholder: 'xxxx-xxxx-xxxx-xxxx',
                    help: 'Create one in Bluesky under Settings, Privacy and security, App passwords. Never your account password.'),
                new ConnectField('service', 'Hosting provider', ConnectField::URL, required: false, placeholder: self::DEFAULT_SERVICE,
                    help: 'Leave empty unless your account lives on your own server.'),
            ],
            postTypes: [
                new PostType('feed', 'Post', textMax: 300, countBy: PostType::GRAPHEMES, textRequired: true, mediaMax: self::MAX_IMAGES),
            ],
            features: ['firstComment' => true, 'thread' => true, 'deletePost' => true, 'nativeIdempotency' => false],
            connectHelp: 'Bluesky connects with an app password: a separate password you create for Zenister and can remove at any time.',
            helpUrl: 'https://bsky.app/settings/app-passwords',
            inbox: $this->inboxManifest(),
        );
    }

    public function auth(): AuthFlow
    {
        return $this;
    }

    public function inputRules(): array
    {
        return [
            'handle' => ['required', 'string', 'max:253'],
            'app_password' => ['required', 'string', 'max:100'],
            'service' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function start(ConnectAttempt $attempt): ConnectChallenge
    {
        return ConnectChallenge::none();
    }

    public function finish(ConnectAttempt $attempt, array $callback): array
    {
        $handle = self::normaliseHandle((string) ($attempt->input['handle'] ?? ''));
        $password = trim((string) ($attempt->input['app_password'] ?? ''));

        if ($handle === null) {
            throw new InvalidInput('Enter your full handle, like you.bsky.social.', 'handle');
        }

        if (! preg_match(self::APP_PASSWORD, $password)) {
            throw new InvalidInput('That does not look like an app password. Create one in Bluesky (it looks like xxxx-xxxx-xxxx-xxxx) and never use your account password here.', 'app_password');
        }

        $typed = trim((string) ($attempt->input['service'] ?? ''));
        $service = self::normaliseService($typed !== '' ? $typed : ($attempt->app->get('service_url') ?? self::DEFAULT_SERVICE));

        $url = "{$service}/xrpc/com.atproto.server.createSession";

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url, 'service')
            ->post($url, ['identifier' => $handle, 'password' => $password]));

        if ($response->status() === 401 || $response->json('error') === 'AuthenticationRequired') {
            throw new InvalidInput('Bluesky did not accept that handle and app password. Check both and try again.', 'app_password', 'invalid_credentials');
        }

        if ($response->failed() || ! is_string($response->json('accessJwt')) || ! is_string($response->json('did'))) {
            throw $this->failure($response);
        }

        $did = (string) $response->json('did');
        $tokens = $this->tokens((array) $response->json());
        $pds = $this->pdsFrom((array) $response->json('didDoc'), $service);

        $profile = $this->profile($pds, (string) $tokens->accessToken, $did, (string) $response->json('handle', $handle));

        return [new ConnectedAccount($profile, $tokens)];
    }

    public function refresh(ChannelContext $ctx): TokenSet
    {
        $refreshToken = $ctx->tokens->refreshToken;

        if ($refreshToken === null || $refreshToken === '') {
            throw new AuthExpired('The Bluesky session is gone. Reconnect the channel.', 'token_missing');
        }

        $url = $this->service($ctx).'/xrpc/com.atproto.server.refreshSession';

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)->withToken($refreshToken)->post($url));

        if ($response->failed() || ! is_string($response->json('accessJwt'))) {
            throw $this->failure($response);
        }

        return $this->tokens((array) $response->json());
    }

    public function revoke(ChannelContext $ctx): void
    {
        $refreshToken = $ctx->tokens->refreshToken;

        if ($refreshToken === null || $refreshToken === '') {
            return;
        }

        $url = $this->service($ctx).'/xrpc/com.atproto.server.deleteSession';

        PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)->withToken($refreshToken)->post($url));
    }

    public function health(ChannelContext $ctx): ChannelProfile
    {
        return $this->profile(
            $this->service($ctx),
            $this->accessToken($ctx),
            $ctx->channel->external_id,
            ltrim((string) $ctx->channel->handle, '@'),
            strict: true,
        );
    }

    public function channelLimits(ChannelContext $ctx): array
    {
        return [];
    }

    public function plan(PublishRequest $request): StepPlan
    {
        $steps = [];

        foreach (self::parts($request) as $part => $content) {
            self::assertPublishable($content['media']);

            foreach (array_keys($content['media']) as $position) {
                // Uploading a blob twice only leaves an unused blob behind.
                $steps[] = new Step(self::uploadKey($part, $position), repeatable: true, payload: ['part' => $part, 'media' => $position]);
            }

            // Creating the record twice would post twice.
            $steps[] = new Step(self::recordKey($part), repeatable: false, payload: ['part' => $part]);
        }

        return new StepPlan(...$steps);
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $parts = self::parts($request);
        $part = (int) ($step->payload['part'] ?? 0);

        if (! isset($parts[$part])) {
            throw new NotImplementedYet(self::LABEL, "the publishing step [{$step->key}]");
        }

        if (isset($step->payload['media'])) {
            $media = $parts[$part]['media'][(int) $step->payload['media']]
                ?? throw new NotImplementedYet(self::LABEL, "the publishing step [{$step->key}]");

            return StepResult::done(['blob' => $this->uploadBlob($media, $ctx)]);
        }

        if ($step->key !== self::recordKey($part)) {
            throw new NotImplementedYet(self::LABEL, "the publishing step [{$step->key}]");
        }

        $record = [
            '$type' => 'app.bsky.feed.post',
            'text' => $parts[$part]['text'],
            'createdAt' => CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ];

        if (($facets = self::linkFacets($parts[$part]['text'])) !== []) {
            $record['facets'] = $facets;
        }

        if (is_array($request->options['langs'] ?? null) && $request->options['langs'] !== []) {
            $record['langs'] = array_values(array_slice($request->options['langs'], 0, 3));
        }

        $images = [];

        foreach ($parts[$part]['media'] as $position => $media) {
            $blob = $done->get(self::uploadKey($part, $position))['blob']
                ?? throw new PermanentError('An image was not uploaded to Bluesky. Try again.', 'media_rejected');

            $images[] = [
                'alt' => (string) ($media->altText ?? ''),
                'image' => $blob,
                ...($media->width !== null && $media->height !== null && $media->width > 0 && $media->height > 0
                    ? ['aspectRatio' => ['width' => $media->width, 'height' => $media->height]]
                    : []),
            ];
        }

        if ($images !== []) {
            $record['embed'] = ['$type' => 'app.bsky.embed.images', 'images' => $images];
        }

        // A thread: every part replies to the one before it, and names the first as the root.
        if ($part > 0) {
            $root = $done->get(self::recordKey(0));
            $parent = $done->get(self::recordKey($part - 1));

            if (! isset($root['uri'], $root['cid'], $parent['uri'], $parent['cid'])) {
                throw new PermanentError('The earlier part of this thread was not published. Try again.', 'platform_rejected');
            }

            $record['reply'] = [
                'root' => ['uri' => $root['uri'], 'cid' => $root['cid']],
                'parent' => ['uri' => $parent['uri'], 'cid' => $parent['cid']],
            ];
        }

        $url = $this->service($ctx).'/xrpc/com.atproto.repo.createRecord';

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)
            ->withToken($this->accessToken($ctx))
            ->post($url, [
                'repo' => $ctx->channel->external_id,
                'collection' => 'app.bsky.feed.post',
                'record' => $record,
            ]));

        if ($response->failed() || ! is_string($response->json('uri'))) {
            throw $this->failure($response);
        }

        return $this->recordResult($part, count($parts), (string) $response->json('uri'), (string) $response->json('cid', ''), $ctx, $done);
    }

    /**
     * Did a record step that was started and never answered happen? The
     * account's own records are read back from its server, which is the
     * source of truth for them: a post with this exact text (and, for a
     * thread part, this parent) written since the step started is ours.
     */
    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        $parts = self::parts($request);
        $part = (int) ($step->payload['part'] ?? 0);
        $startedAt = $step->payload['started_at'] ?? null;

        if (! isset($parts[$part]) || $step->key !== self::recordKey($part) || ! is_string($startedAt)) {
            return null;
        }

        $since = CarbonImmutable::parse($startedAt)->subMinutes(2);
        $parent = $part > 0 ? ($done->get(self::recordKey($part - 1))['uri'] ?? null) : null;

        $url = $this->service($ctx).'/xrpc/com.atproto.repo.listRecords';

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)
            ->withToken($this->accessToken($ctx))
            ->get($url, ['repo' => $ctx->channel->external_id, 'collection' => 'app.bsky.feed.post', 'limit' => 50]));

        if ($response->failed() || ! is_array($response->json('records'))) {
            throw $this->failure($response);
        }

        foreach ($response->json('records') as $record) {
            $value = (array) ($record['value'] ?? []);

            try {
                $createdAt = CarbonImmutable::parse((string) ($value['createdAt'] ?? ''));
            } catch (\Throwable) {
                continue;
            }

            if (($value['text'] ?? null) === $parts[$part]['text']
                && ($value['reply']['parent']['uri'] ?? null) === $parent
                && $createdAt->greaterThanOrEqualTo($since)
                && is_string($record['uri'] ?? null)) {
                return $this->recordResult($part, count($parts), $record['uri'], (string) ($record['cid'] ?? ''), $ctx, $done);
            }
        }

        return StepResult::absent();
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        $url = $this->service($ctx).'/xrpc/com.atproto.repo.deleteRecord';

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)
            ->withToken($this->accessToken($ctx))
            ->post($url, [
                'repo' => $ctx->channel->external_id,
                'collection' => 'app.bsky.feed.post',
                'rkey' => self::rkey($externalId),
            ]));

        if ($response->failed()) {
            throw $this->failure($response);
        }
    }

    public function resources(string $kind, ChannelContext $ctx, array $params = []): array
    {
        return [];
    }

    /**
     * "@Name.bsky.social " -> "name.bsky.social"; a bare name gets ".bsky.social".
     */
    public static function normaliseHandle(string $handle): ?string
    {
        $handle = strtolower(ltrim(trim($handle), '@'));

        if ($handle !== '' && ! str_contains($handle, '.')) {
            $handle .= '.bsky.social';
        }

        return preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$/', $handle) ? $handle : null;
    }

    /**
     * Link facets for the URLs in a text. AT Protocol indexes are UTF-8 byte offsets.
     *
     * @return list<array<string, mixed>>
     */
    public static function linkFacets(string $text): array
    {
        $facets = [];

        if (preg_match_all('~https?://[^\s<>"\')\]]+~u', $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$url, $offset]) {
                $url = rtrim($url, '.,;:!?');

                $facets[] = [
                    'index' => ['byteStart' => $offset, 'byteEnd' => $offset + strlen($url)],
                    'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => $url]],
                ];
            }
        }

        return $facets;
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

    private static function recordKey(int $part): string
    {
        return $part === 0 ? 'create_record' : "thread:{$part}";
    }

    private static function uploadKey(int $part, int $position): string
    {
        return ($part === 0 ? '' : "thread:{$part}:")."media:{$position}:upload";
    }

    /**
     * What Bluesky takes today: up to four JPEG, PNG or WebP images of at
     * most 1 MB each. Said while planning, so it is caught before scheduling.
     *
     * @param  list<PublishMedia>  $media
     */
    private static function assertPublishable(array $media): void
    {
        if (count($media) > self::MAX_IMAGES) {
            throw new InvalidInput('Bluesky allows at most '.self::MAX_IMAGES.' images per post.', 'media', 'too_many_media');
        }

        foreach ($media as $file) {
            if ($file->isVideo()) {
                throw new NotImplementedYet(self::LABEL, 'publishing video');
            }

            if (! in_array($file->mimeType, self::IMAGE_TYPES, true)) {
                throw new InvalidInput('Bluesky accepts JPEG, PNG and WebP images.', 'media', 'media_type_not_supported');
            }

            if ($file->sizeBytes !== null && $file->sizeBytes > self::MAX_IMAGE_BYTES) {
                throw new InvalidInput('Bluesky accepts images up to 1 MB. Use a smaller image.', 'media', 'media_too_large');
            }
        }
    }

    /**
     * @return array<string, mixed> The blob reference to embed.
     */
    private function uploadBlob(PublishMedia $media, ChannelContext $ctx): array
    {
        $bytes = $media->contents();

        if (strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw new PermanentError('Bluesky accepts images up to 1 MB. Use a smaller image.', 'media_rejected');
        }

        $url = $this->service($ctx).'/xrpc/com.atproto.repo.uploadBlob';

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)
            ->withToken($this->accessToken($ctx))
            ->withBody($bytes, $media->mimeType)
            ->post($url));

        if ($response->failed() || ! is_array($response->json('blob'))) {
            throw $this->failure($response);
        }

        return $response->json('blob');
    }

    /**
     * The result of a record step: the last part of the plan publishes the
     * target (as the first post of the thread), the others are checkpoints.
     */
    private function recordResult(int $part, int $count, string $uri, string $cid, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $data = ['uri' => $uri, 'cid' => $cid];

        if ($part < $count - 1) {
            return StepResult::done($data);
        }

        $rootUri = $part === 0 ? $uri : (string) ($done->get(self::recordKey(0))['uri'] ?? $uri);
        $handle = ltrim((string) $ctx->channel->handle, '@') ?: $ctx->channel->external_id;

        return StepResult::published($rootUri, "https://bsky.app/profile/{$handle}/post/".self::rkey($rootUri), $data);
    }

    private static function normaliseService(string $service): string
    {
        $service = trim($service);

        if (! preg_match('~^https?://~i', $service)) {
            $service = "https://{$service}";
        }

        $parts = parse_url($service);

        return strtolower(($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? ''));
    }

    private static function rkey(string $uri): string
    {
        return (string) last(explode('/', $uri));
    }

    /**
     * The account's own server, from the DID document in the session answer.
     *
     * @param  array<string, mixed>  $didDoc
     */
    private function pdsFrom(array $didDoc, string $fallback): string
    {
        foreach ((array) ($didDoc['service'] ?? []) as $service) {
            $endpoint = $service['serviceEndpoint'] ?? null;

            if (str_ends_with((string) ($service['id'] ?? ''), '#atproto_pds') && is_string($endpoint) && str_starts_with($endpoint, 'https://')) {
                return rtrim($endpoint, '/');
            }
        }

        return $fallback;
    }

    private function service(ChannelContext $ctx): string
    {
        return (string) $ctx->meta('service', $ctx->app->get('service_url') ?? self::DEFAULT_SERVICE);
    }

    private function accessToken(ChannelContext $ctx): string
    {
        return $ctx->tokens->accessToken
            ?? throw new AuthExpired('The Bluesky session is gone. Reconnect the channel.', 'token_missing');
    }

    /**
     * @param  bool  $strict  Fail when the profile cannot be read (health check); otherwise fall back to the session's handle.
     */
    private function profile(string $service, string $accessToken, string $did, string $handle, bool $strict = false): ChannelProfile
    {
        $url = "{$service}/xrpc/app.bsky.actor.getProfile";

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)->withToken($accessToken)->get($url, ['actor' => $did]));

        if ($response->failed() && $strict) {
            throw $this->failure($response);
        }

        $handle = (string) ($response->successful() ? $response->json('handle', $handle) : $handle);

        return new ChannelProfile(
            externalId: $did,
            name: (string) ($response->successful() ? $response->json('displayName', '') : '') ?: $handle,
            handle: "@{$handle}",
            avatarUrl: $response->successful() ? $response->json('avatar') : null,
            profileUrl: "https://bsky.app/profile/{$handle}",
            metadata: ['service' => $service],
        );
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function tokens(array $session): TokenSet
    {
        $now = CarbonImmutable::now();

        return new TokenSet(
            accessToken: (string) $session['accessJwt'],
            refreshToken: is_string($session['refreshJwt'] ?? null) ? $session['refreshJwt'] : null,
            expiresAt: self::jwtExpiry((string) $session['accessJwt']) ?? $now->addHours(2),
            refreshExpiresAt: is_string($session['refreshJwt'] ?? null) ? self::jwtExpiry($session['refreshJwt']) : null,
            refreshable: true,
            // The access token lasts about two hours and is renewed when it is
            // needed. The daily refresh only keeps the session itself alive.
            refreshAt: $now->addDay(),
        );
    }

    private static function jwtExpiry(string $jwt): ?CarbonImmutable
    {
        $payload = explode('.', $jwt)[1] ?? '';
        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);

        return is_array($claims) && is_numeric($claims['exp'] ?? null)
            ? CarbonImmutable::createFromTimestampUTC((int) $claims['exp'])
            : null;
    }

    private function failure(Response $response): ConnectorException
    {
        $error = (string) $response->json('error', '');
        $message = (string) $response->json('message', '');

        if (in_array($error, ['ExpiredToken', 'InvalidToken', 'AccountDeactivated', 'AccountTakedown', 'AuthMissing'], true)) {
            return new AuthExpired('The Bluesky session has expired or the app password was removed. Reconnect the channel.', 'token_revoked', $response->status());
        }

        if ($response->status() === 400) {
            return new PermanentError('Bluesky refused the request'.($message !== '' ? ': '.PlatformHttp::clip($message) : '').'.', 'platform_rejected', 400);
        }

        return PlatformHttp::failure(self::LABEL, $response, $message);
    }
}
