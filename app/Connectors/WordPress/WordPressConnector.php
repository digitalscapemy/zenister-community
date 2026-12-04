<?php

namespace App\Connectors\WordPress;

use App\Connectors\ConnectorCatalog;
use App\Connectors\Contracts\AuthFlow;
use App\Connectors\Contracts\Connector;
use App\Connectors\Contracts\InboxSource;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Manifest\ConnectField;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Manifest\OptionField;
use App\Connectors\Manifest\PostType;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectAttempt;
use App\Connectors\Runtime\ConnectChallenge;
use App\Connectors\Runtime\ConnectedAccount;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\MediaBytes;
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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Self-hosted WordPress sites, through the REST API and an application
 * password (WordPress 5.6 and later).
 *
 * Works today: connect (site URL, username, application password, checked
 * against `users/me`), profile and health, disconnect, and publishing an
 * article with images: each image is uploaded to the site's media library
 * with its alt text, the first becomes the featured image (unless that is
 * switched off) and the others are placed at the end of the article. The
 * "Authorize application" redirect and video come later.
 */
final class WordPressConnector implements AuthFlow, CommentsOnPosts, Connector, InboxSource, Publisher
{
    /** The first comment under a published post (CommentsOnPosts). */
    use WordPressComments;

    /** Inbox (InboxSource): comments on the site's articles. */
    use WordPressInbox;

    private const LABEL = 'WordPress';

    /** Most images in one article: the first can be the featured image, the others go into the content. */
    public const MAX_IMAGES = 20;

    /** Image types every WordPress site takes, and the file extension an upload gets. */
    private const IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    /** Seconds one image upload may take. Below the engine's lease. */
    private const UPLOAD_TIMEOUT = 100;

    public function __construct(private ConnectorCatalog $catalog) {}

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->catalog->get('wordpress') ?? throw new \LogicException('WordPress is missing from the catalog.'),
            connectFields: [
                new ConnectField('site_url', 'Site address', ConnectField::URL, placeholder: 'https://blog.example.com',
                    help: 'The address of your WordPress site. It must use https.'),
                new ConnectField('username', 'Username', placeholder: 'editor',
                    help: 'The WordPress user that posts will be published as.'),
                new ConnectField('app_password', 'Application password', ConnectField::PASSWORD, placeholder: 'xxxx xxxx xxxx xxxx xxxx xxxx',
                    help: 'In WordPress, open Users, Profile, Application Passwords, add one named "Zenister" and paste it here. Never your login password.'),
            ],
            postTypes: [
                new PostType('article', 'Article', textRequired: true, mediaMax: self::MAX_IMAGES),
            ],
            features: ['firstComment' => true, 'thread' => false, 'deletePost' => true, 'nativeIdempotency' => false],
            inbox: $this->inboxManifest(),
            options: [
                new OptionField('title', 'Title', max: 200, help: 'Left empty, the first line of the text is the title.'),
                new OptionField('status', 'Publish as', OptionField::SELECT, choices: ['publish' => 'Published', 'draft' => 'Draft on the site']),
                new OptionField('featured_image', 'First image is the featured image', OptionField::BOOLEAN,
                    help: 'On unless you switch it off. The other images are placed at the end of the article; switched off, all of them are.'),
                new OptionField('excerpt', 'Excerpt', OptionField::TEXTAREA, max: 500),
                new OptionField('slug', 'Slug', max: 200, help: 'The last part of the article\'s address. WordPress makes one from the title when this is empty.'),
            ],
            connectHelp: 'WordPress connects with an application password: a separate password you create for Zenister and can revoke at any time.',
            helpUrl: 'https://wordpress.org/documentation/article/application-passwords/',
        );
    }

    public function auth(): AuthFlow
    {
        return $this;
    }

    public function inputRules(): array
    {
        return [
            'site_url' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:100'],
            'app_password' => ['required', 'string', 'max:255'],
        ];
    }

    public function start(ConnectAttempt $attempt): ConnectChallenge
    {
        return ConnectChallenge::none();
    }

    public function finish(ConnectAttempt $attempt, array $callback): array
    {
        $site = self::normaliseSite((string) ($attempt->input['site_url'] ?? ''));
        $username = trim((string) ($attempt->input['username'] ?? ''));
        $password = trim((string) ($attempt->input['app_password'] ?? ''));

        [$apiRoot, $root] = $this->discover($site);

        $response = $this->get("{$apiRoot}/wp/v2/users/me", $username, $password, ['context' => 'edit'], 'site_url');

        if (in_array($response->status(), [400, 401, 403], true)) {
            throw new InvalidInput('WordPress did not accept that username and application password. Check both, and that application passwords are enabled on the site.', 'app_password', 'invalid_credentials');
        }

        if ($response->failed() || ! is_numeric($response->json('id'))) {
            throw PlatformHttp::failure(self::LABEL, $response, (string) $response->json('message', ''));
        }

        if ($response->json('capabilities.publish_posts') === false) {
            throw new InvalidInput('This WordPress user is not allowed to publish posts. Use an Author, Editor or Administrator.', 'username', 'permission_missing');
        }

        $home = is_string($root['home'] ?? null) && str_starts_with($root['home'], 'https://') ? rtrim($root['home'], '/') : $site;
        $host = (string) parse_url($home, PHP_URL_HOST);
        $path = rtrim((string) parse_url($home, PHP_URL_PATH), '/');
        $userId = (int) $response->json('id');

        return [new ConnectedAccount(
            new ChannelProfile(
                externalId: "{$host}{$path}#{$userId}",
                name: trim(html_entity_decode((string) ($root['name'] ?? ''))) ?: $host,
                handle: (string) $response->json('slug', $username),
                avatarUrl: $response->json('avatar_urls.96'),
                profileUrl: $home,
                metadata: ['site_url' => $home, 'api_root' => $apiRoot, 'wp_user_id' => $userId],
            ),
            new TokenSet(accessToken: $password, extra: ['username' => $username]),
            'blog',
        )];
    }

    public function refresh(ChannelContext $ctx): TokenSet
    {
        throw new NotImplementedYet(self::LABEL, 'refreshing a token (application passwords do not expire)');
    }

    public function revoke(ChannelContext $ctx): void
    {
        // The person removes the application password in WordPress; Zenister only forgets it.
    }

    public function health(ChannelContext $ctx): ChannelProfile
    {
        [$username, $password] = $this->secret($ctx);
        $response = $this->get($this->apiRoot($ctx).'/wp/v2/users/me', $username, $password, ['context' => 'edit']);

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return new ChannelProfile(
            externalId: $ctx->channel->external_id,
            name: $ctx->channel->name,
            handle: (string) $response->json('slug', $ctx->channel->handle),
            avatarUrl: $response->json('avatar_urls.96') ?? $ctx->channel->avatar_url,
            profileUrl: $ctx->channel->profile_url,
        );
    }

    public function channelLimits(ChannelContext $ctx): array
    {
        return [];
    }

    public function plan(PublishRequest $request): StepPlan
    {
        self::assertPublishable($request);

        $steps = [];

        foreach ($request->media as $position => $file) {
            // An upload only adds a file to the site's media library. It looks for its own earlier upload first, so running it again adds nothing.
            $steps[] = new Step(self::uploadKey($position, $file), repeatable: true, payload: ['media' => $position]);
        }

        // Creating the post twice would publish it twice.
        $steps[] = new Step('create_post', repeatable: false);

        return new StepPlan(...$steps);
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        self::assertPublishable($request);

        if (isset($step->payload['media'])) {
            $position = (int) $step->payload['media'];
            $file = $request->media[$position] ?? null;

            if ($file === null || $step->key !== self::uploadKey($position, $file)) {
                throw new NotImplementedYet(self::LABEL, "the publishing step [{$step->key}]");
            }

            return $this->uploadImage($file, $request, $ctx);
        }

        if ($step->key !== 'create_post') {
            throw new NotImplementedYet(self::LABEL, "the publishing step [{$step->key}]");
        }

        $images = [];

        foreach ($request->media as $position => $file) {
            $uploaded = $done->get(self::uploadKey($position, $file));

            if (! is_numeric($uploaded['id'] ?? null)) {
                throw new PermanentError('An image was not uploaded to the WordPress site. Try again.', 'media_rejected');
            }

            $images[] = ['id' => (int) $uploaded['id'], 'url' => (string) ($uploaded['url'] ?? ''), 'alt' => (string) ($file->altText ?? '')];
        }

        // The first image is the featured image unless the person switched that off; the others sit in the article.
        $featured = $images !== [] && self::featuresFirstImage($request) ? array_shift($images) : null;

        [$username, $password] = $this->secret($ctx);
        $url = $this->apiRoot($ctx).'/wp/v2/posts';

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)
            ->withBasicAuth($username, $password)
            ->post($url, array_filter([
                'title' => trim((string) ($request->options['title'] ?? '')) ?: self::deriveTitle($request->text),
                'content' => self::toHtml($request->text).self::imagesHtml($images),
                'status' => in_array($request->options['status'] ?? null, ['publish', 'draft'], true) ? $request->options['status'] : 'publish',
                'excerpt' => $request->options['excerpt'] ?? null,
                'slug' => $request->options['slug'] ?? null,
                'featured_media' => $featured['id'] ?? null,
            ], fn ($value) => $value !== null && $value !== '')));

        if ($response->failed() || ! is_numeric($response->json('id'))) {
            throw $this->failure($response);
        }

        return StepResult::published((string) $response->json('id'), $response->json('link'));
    }

    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        // Searching the site for the post is part of the publishing engine.
        return null;
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        [$username, $password] = $this->secret($ctx);
        $url = $this->apiRoot($ctx).'/wp/v2/posts/'.rawurlencode($externalId);

        $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)->withBasicAuth($username, $password)->delete($url));

        if ($response->failed() && $response->status() !== 404) {
            throw $this->failure($response);
        }
    }

    public function resources(string $kind, ChannelContext $ctx, array $params = []): array
    {
        return [];
    }

    /**
     * "blog.example.com/" -> "https://blog.example.com"
     */
    public static function normaliseSite(string $site): string
    {
        $site = trim($site);

        if ($site === '') {
            throw new InvalidInput('Enter the address of your WordPress site.', 'site_url');
        }

        if (! preg_match('~^[a-z][a-z0-9+.-]*://~i', $site)) {
            $site = "https://{$site}";
        }

        try {
            $host = SafeHttp::inspect($site)['host'];
        } catch (UnsafeUrlException $e) {
            throw new InvalidInput($e->getMessage(), 'site_url', 'unsafe_url', $e);
        }

        return "https://{$host}".rtrim((string) parse_url($site, PHP_URL_PATH), '/');
    }

    public static function deriveTitle(string $text): string
    {
        $first = trim((string) strtok(trim($text), "\n"));

        return $first === '' ? 'Untitled' : mb_strimwidth($first, 0, 80, '…');
    }

    /**
     * Plain text to paragraphs. Everything is escaped: no HTML passes through.
     */
    public static function toHtml(string $text): string
    {
        $paragraphs = array_filter(array_map('trim', preg_split('/\R{2,}/', $text) ?: []), fn (string $p) => $p !== '');

        return implode("\n", array_map(fn (string $p) => '<p>'.nl2br(e($p), false).'</p>', $paragraphs));
    }

    /**
     * Images as figures, appended to the article. Everything is escaped;
     * the address is the one the site itself gave for its own upload.
     *
     * @param  list<array{id: int, url: string, alt: string}>  $images
     */
    public static function imagesHtml(array $images): string
    {
        $html = '';

        foreach ($images as $image) {
            $html .= "\n".'<figure class="wp-block-image size-full"><img src="'.e($image['url']).'" alt="'.e($image['alt']).'" class="wp-image-'.$image['id'].'"></figure>';
        }

        return $html;
    }

    /**
     * What a WordPress article takes besides its text: images. Said while
     * planning, so it is caught before scheduling.
     *
     * @throws InvalidInput
     */
    private static function assertPublishable(PublishRequest $request): void
    {
        if (count($request->media) > self::MAX_IMAGES) {
            throw new InvalidInput('A WordPress article can carry at most '.self::MAX_IMAGES.' images.', 'media', 'too_many_media');
        }

        foreach ($request->media as $file) {
            if (! isset(self::IMAGE_TYPES[$file->mimeType])) {
                throw new InvalidInput($file->isVideo()
                    ? 'Video cannot be published to WordPress yet. Remove it, or leave this channel out.'
                    : 'WordPress articles take JPEG, PNG, GIF and WebP images.', 'media', 'media_type_not_supported');
            }
        }
    }

    private static function featuresFirstImage(PublishRequest $request): bool
    {
        // On unless it was clearly switched off (false, "false", 0, "off").
        return filter_var($request->options['featured_image'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    /**
     * The step that uploads one image. A different file in the same place
     * is a different step, so an upload is never reused for another image.
     */
    private static function uploadKey(int $position, PublishMedia $file): string
    {
        return "media:{$position}:upload:".substr(sha1($file->id), 0, 8);
    }

    /**
     * The name an upload gets in the media library: the same for the same
     * image of the same target, so an earlier upload can be found again.
     */
    private static function uploadSlug(PublishRequest $request, PublishMedia $file): string
    {
        return 'zenister-'.substr(sha1($request->idempotencyKey.'|'.$file->id), 0, 20);
    }

    /**
     * Put one image into the site's media library (`POST /wp/v2/media`),
     * with its alt text. If an earlier run already did (the answer was
     * lost), that upload is used instead of making a second one.
     */
    private function uploadImage(PublishMedia $file, PublishRequest $request, ChannelContext $ctx): StepResult
    {
        [$username, $password] = $this->secret($ctx);
        $url = $this->apiRoot($ctx).'/wp/v2/media';
        $slug = self::uploadSlug($request, $file);

        $existing = $this->get($url, $username, $password, ['slug' => $slug, 'per_page' => 1, '_fields' => 'id,source_url']);

        if ($existing->successful() && is_numeric($existing->json('0.id')) && is_string($existing->json('0.source_url'))) {
            return StepResult::done(['id' => (int) $existing->json('0.id'), 'url' => $existing->json('0.source_url')]);
        }

        if ($existing->status() === 401) {
            throw $this->failure($existing);
        }

        $stream = MediaBytes::stream($file);

        try {
            $response = PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url)
                ->timeout(self::UPLOAD_TIMEOUT)
                ->withBasicAuth($username, $password)
                ->attach('file', $stream, $slug.'.'.self::IMAGE_TYPES[$file->mimeType], ['Content-Type' => $file->mimeType])
                ->post($url, array_filter([
                    'slug' => $slug,
                    'alt_text' => (string) ($file->altText ?? ''),
                ], fn (string $value) => $value !== '')));
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $id = $response->json('id');
        $source = $response->json('source_url');

        if ($response->failed() || ! is_numeric($id) || ! is_string($source) || ! str_starts_with($source, 'http')) {
            throw $this->uploadFailure($response);
        }

        return StepResult::done(['id' => (int) $id, 'url' => $source]);
    }

    /**
     * Why the site did not take an image, in words the person can act on.
     */
    private function uploadFailure(Response $response): ConnectorException
    {
        $status = $response->status();
        $code = (string) $response->json('code', '');
        $message = PlatformHttp::clip((string) $response->json('message', ''));

        return match (true) {
            $status === 413, str_contains($code, 'too_big'), str_contains($code, 'too_large') => new PermanentError('The WordPress site refused the image as too large. Use a smaller image, or raise the upload limit of the site.', 'media_rejected', $status),
            in_array($code, ['rest_cannot_create', 'rest_forbidden'], true) => new PermanentError('This WordPress user is not allowed to upload images. Use an Author, Editor or Administrator.', 'account_restricted', $status),
            str_starts_with($code, 'rest_upload_') => new PermanentError('The WordPress site did not accept the image'.($message !== '' ? ": {$message}" : '').'.', 'media_rejected', $status),
            $response->successful() => new TransientError('The WordPress site did not say where it put the image. It will be tried again.'),
            default => $this->failure($response),
        };
    }

    /**
     * Find the REST API root: pretty permalinks first, then `?rest_route=`.
     * Unauthenticated, so redirects (www, trailing slash) are followed safely.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function discover(string $site): array
    {
        foreach (["{$site}/wp-json", "{$site}/?rest_route="] as $apiRoot) {
            try {
                $response = SafeHttp::get("{$apiRoot}/");
            } catch (UnsafeUrlException $e) {
                throw new InvalidInput($e->getMessage(), 'site_url', 'unsafe_url', $e);
            } catch (ConnectionException) {
                throw new InvalidInput('We could not reach that site. Check the address and that the site is online.', 'site_url', 'unreachable');
            }

            $namespaces = $response->json('namespaces');

            if ($response->successful() && is_array($namespaces) && in_array('wp/v2', $namespaces, true)) {
                return [$apiRoot, (array) $response->json()];
            }
        }

        throw new InvalidInput('We found no WordPress REST API at that address. The site needs WordPress 5.6 or later with the REST API reachable.', 'site_url', 'not_wordpress');
    }

    /**
     * An authenticated GET. Never follows redirects, so the credentials
     * cannot be carried to another host.
     *
     * @param  array<string, mixed>  $query
     */
    private function get(string $url, string $username, string $password, array $query = [], ?string $field = null): Response
    {
        if ($query !== []) {
            // Appended by hand: the API root can already carry `?rest_route=`.
            $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($query);
        }

        return PlatformHttp::send(self::LABEL, fn () => PlatformHttp::userHost($url, $field)->withBasicAuth($username, $password)->get($url));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function secret(ChannelContext $ctx): array
    {
        $username = $ctx->tokens->extra['username'] ?? null;
        $password = $ctx->tokens->accessToken;

        if (! is_string($username) || $username === '' || $password === null || $password === '') {
            throw new AuthExpired('The WordPress application password is missing. Reconnect the site.', 'token_missing');
        }

        return [$username, $password];
    }

    private function apiRoot(ChannelContext $ctx): string
    {
        $root = $ctx->meta('api_root');

        if (! is_string($root) || $root === '') {
            throw new AuthExpired('Reconnect this WordPress site.', 'token_missing');
        }

        return $root;
    }

    private function failure(Response $response): ConnectorException
    {
        $message = (string) $response->json('message', '');

        // WordPress answers 401, or 403 with an "rest_*" code, when the application password stops working.
        if ($response->status() === 401 || in_array($response->json('code'), ['incorrect_password', 'invalid_username', 'rest_not_logged_in', 'application_passwords_disabled'], true)) {
            return new AuthExpired('WordPress no longer accepts the application password. Reconnect the site.', 'token_revoked', $response->status());
        }

        return PlatformHttp::failure(self::LABEL, $response, $message);
    }
}
