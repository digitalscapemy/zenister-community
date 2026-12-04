<?php

namespace App\Connectors\Tumblr;

use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Manifest\OptionField;
use App\Connectors\Manifest\PostType;
use App\Connectors\OAuth\OAuth2Connector;
use App\Connectors\Runtime\AppCredentials;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\Checkpoint;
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
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Tumblr blogs (API v2, OAuth 2, posts in the Neue Post Format).
 *
 * Works today: connect (every blog of the account as a candidate), refresh,
 * health, text posts, photo posts (up to 30 images with alt text), link
 * posts, one video, an optional title and tags, delete.
 *
 * A post is one request: the files travel with it as a multipart form,
 * streamed from storage. Tumblr has no revoke endpoint, and the blogs of
 * one account share its token, so a disconnect only forgets it here.
 */
final class TumblrConnector extends OAuth2Connector implements Publisher
{
    private const API = 'https://api.tumblr.com/v2';

    /** One text block; the text is sent as one block per paragraph. */
    private const MAX_BLOCK_TEXT = 4096;

    private const MAX_IMAGES = 30;

    private const MAX_IMAGE_BYTES = 10 * 1_048_576;

    private const MAX_VIDEO_BYTES = 500 * 1_048_576;

    private const MAX_VIDEO_MS = 600_000;

    private const MAX_TAGS = 30;

    private const MAX_TAG = 140;

    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    private const VIDEO_TYPES = ['video/mp4', 'video/quicktime'];

    protected string $clientIdField = 'consumer_key';

    protected string $clientSecretField = 'consumer_secret';

    protected string $kind = 'blog';

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->definition(),
            postTypes: [
                new PostType('post', 'Post', textMax: self::MAX_BLOCK_TEXT, mediaMax: self::MAX_IMAGES),
            ],
            features: ['firstComment' => false, 'thread' => false, 'deletePost' => true, 'nativeIdempotency' => false],
            options: [
                new OptionField('title', 'Title', max: 250, help: 'Shown as a heading above the text.'),
                new OptionField('tags', 'Tags', OptionField::TAGS, max: self::MAX_TAGS),
                new OptionField('link_url', 'Link', OptionField::URL, max: 2000, help: 'Added to the post as a link card.'),
                new OptionField('link_title', 'Link title', max: 250),
                new OptionField('link_description', 'Link description', OptionField::TEXTAREA, max: 1000),
                new OptionField('source_url', 'Source link', OptionField::URL, max: 2000, help: 'Where the content comes from, shown as the post\'s source.'),
            ],
        );
    }

    public function health(ChannelContext $ctx): ChannelProfile
    {
        foreach ($this->blogs($this->accessToken($ctx)) as $blog) {
            if ($blog->externalId === $ctx->channel->external_id) {
                return $blog;
            }
        }

        throw new AuthExpired('This Tumblr account no longer has the blog. Reconnect it with the right account.', 'account_mismatch');
    }

    public function channelLimits(ChannelContext $ctx): array
    {
        return [];
    }

    public function plan(PublishRequest $request): StepPlan
    {
        self::options($request);
        self::assertPublishable($request);

        // One request creates the post with its files: running it twice would post twice.
        return StepPlan::single('create_post', repeatable: false);
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        if ($step->key !== 'create_post') {
            throw new NotImplementedYet('Tumblr', "the publishing step [{$step->key}]");
        }

        $options = self::options($request);
        self::assertPublishable($request);

        $content = [];
        $streams = [];
        $files = [];
        $url = self::API.'/blog/'.rawurlencode(self::blog($ctx)).'/posts';
        $http = $this->api($url, $ctx)->timeout(900);

        try {
            foreach ($request->media as $position => $media) {
                $identifier = "media{$position}";
                $streams[] = $stream = MediaBytes::stream($media);
                $files[] = [$identifier, $stream, $media->mimeType];

                $size = $media->width !== null && $media->height !== null ? ['width' => $media->width, 'height' => $media->height] : [];

                $content[] = $media->isVideo()
                    ? ['type' => 'video', 'media' => ['type' => $media->mimeType, 'identifier' => $identifier, ...$size]]
                    : [
                        'type' => 'image',
                        'media' => [['type' => $media->mimeType, 'identifier' => $identifier, ...$size]],
                        ...(trim((string) $media->altText) === '' ? [] : ['alt_text' => mb_substr(trim((string) $media->altText), 0, self::MAX_BLOCK_TEXT)]),
                    ];
            }

            $content = [...self::headBlocks($options), ...$content, ...self::textBlocks($request->text), ...self::linkBlocks($options)];

            $body = array_filter([
                'content' => $content,
                'state' => 'published',
                'tags' => $options['tags'] === [] ? null : implode(',', $options['tags']),
                'source_url' => $options['source_url'],
            ], fn ($value) => $value !== null);

            if ($files !== []) {
                // The post itself is the form part "json"; each file is a part named after its identifier.
                $http = $http->attach('json', (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), null, ['Content-Type' => 'application/json']);

                foreach ($files as [$identifier, $stream, $mimeType]) {
                    $http = $http->attach($identifier, $stream, $identifier, ['Content-Type' => $mimeType]);
                }
            }

            $response = PlatformHttp::send($this->label(), fn () => $files === [] ? $http->post($url, $body) : $http->post($url));
        } catch (Throwable $e) {
            // After a request the HTTP client owns the streams and closes them; before one, nobody does.
            foreach ($streams as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            throw $e;
        }

        $id = $response->json('response.id_string') ?? $response->json('response.id');

        if ($response->failed() || ! is_scalar($id) || (string) $id === '') {
            throw $this->failure($response);
        }

        return $this->published((string) $id, $ctx);
    }

    /**
     * Did the post get created? The blog's newest posts are read back (they
     * come newest first): one with this text, made since the step started,
     * is ours. A video post is hidden while Tumblr converts it, so for
     * those "not found" proves nothing.
     */
    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        $startedAt = $step->payload['started_at'] ?? null;

        if ($step->key !== 'create_post' || ! is_string($startedAt)) {
            return null;
        }

        $url = self::API.'/blog/'.rawurlencode(self::blog($ctx)).'/posts';
        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->get($url, ['npf' => 'true', 'limit' => 20]));

        if (in_array($response->status(), [401, 429], true) || $response->serverError()) {
            throw $this->failure($response);
        }

        if ($response->failed() || ! is_array($response->json('response.posts'))) {
            return null;
        }

        $since = CarbonImmutable::parse($startedAt)->subMinutes(2)->getTimestamp();
        $wanted = self::fingerprint([...self::headBlocks(self::options($request)), ...self::textBlocks($request->text)]);
        $images = count(array_filter($request->media, fn (PublishMedia $media) => ! $media->isVideo()));

        foreach ($response->json('response.posts') as $post) {
            $blocks = array_values(array_filter((array) ($post['content'] ?? []), 'is_array'));
            $id = $post['id_string'] ?? $post['id'] ?? null;

            if (is_scalar($id)
                && (int) ($post['timestamp'] ?? 0) >= $since
                && self::fingerprint($blocks) === $wanted
                && count(array_filter($blocks, fn (array $block) => ($block['type'] ?? null) === 'image')) === $images) {
                return $this->published((string) $id, $ctx);
            }
        }

        foreach ($request->media as $media) {
            if ($media->isVideo()) {
                return null;
            }
        }

        return StepResult::absent();
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        $url = self::API.'/blog/'.rawurlencode(self::blog($ctx)).'/post/delete';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, ['id' => $externalId]));

        if ($response->failed() && $response->status() !== 404) {
            throw $this->failure($response);
        }
    }

    public function resources(string $kind, ChannelContext $ctx, array $params = []): array
    {
        return [];
    }

    protected function platform(): string
    {
        return 'tumblr';
    }

    protected function authorizeUrl(AppCredentials $app): string
    {
        return 'https://www.tumblr.com/oauth2/authorize';
    }

    protected function tokenUrl(AppCredentials $app): string
    {
        return self::API.'/oauth2/token';
    }

    /**
     * Every blog of the account the person can post to.
     */
    protected function accounts(TokenSet $tokens, array $scopes, AppCredentials $app): array
    {
        $blogs = $this->blogs((string) $tokens->accessToken);

        if ($blogs === []) {
            throw new InvalidInput('This Tumblr account has no blog you can post to.', reason: 'no_account');
        }

        return array_map(fn (ChannelProfile $blog) => new ConnectedAccount($blog, $tokens, $this->kind, $scopes), $blogs);
    }

    protected function profile(string $accessToken, AppCredentials $app): ChannelProfile
    {
        return $this->blogs($accessToken)[0]
            ?? throw new InvalidInput('This Tumblr account has no blog you can post to.', reason: 'no_account');
    }

    /**
     * @return list<ChannelProfile>
     */
    private function blogs(string $accessToken): array
    {
        $url = self::API.'/user/info';
        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->withToken($accessToken)->get($url));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $user = (array) $response->json('response.user', []);
        $blogs = [];

        foreach ((array) ($user['blogs'] ?? []) as $blog) {
            $name = (string) ($blog['name'] ?? '');

            // A blog the person only contributes to without posting rights is no channel.
            if ($name === '' || ($blog['admin'] ?? true) === false || ($blog['can_post'] ?? true) === false) {
                continue;
            }

            $blogs[] = new ChannelProfile(
                externalId: (string) ($blog['uuid'] ?? $name),
                name: (string) ($blog['title'] ?? '') ?: $name,
                handle: $name,
                avatarUrl: $blog['avatar'][0]['url'] ?? null,
                profileUrl: (string) ($blog['url'] ?? "https://www.tumblr.com/{$name}"),
                metadata: ['blog_name' => $name, 'primary' => (bool) ($blog['primary'] ?? false), 'tumblr_user' => $user['name'] ?? null],
            );
        }

        return $blogs;
    }

    /**
     * How Tumblr names the blog in an address: its name, or its uuid.
     */
    private static function blog(ChannelContext $ctx): string
    {
        $name = (string) $ctx->meta('blog_name', '');

        return $name !== '' ? $name : (string) $ctx->channel->external_id;
    }

    /**
     * @return array{title: string|null, tags: list<string>, link_url: string|null, link_title: string|null, link_description: string|null, source_url: string|null}
     *
     * @throws InvalidInput
     */
    private static function options(PublishRequest $request): array
    {
        $text = function (string $name, int $max) use ($request): ?string {
            $value = $request->options[$name] ?? null;

            if ($value === null || $value === '') {
                return null;
            }

            if (! is_string($value) || mb_strlen($value) > $max) {
                throw new InvalidInput("This is too long for Tumblr (at most {$max} characters).", "options.{$name}", 'option_invalid');
            }

            return $value;
        };

        $url = function (string $name) use ($text): ?string {
            $value = $text($name, 2000);

            if ($value !== null && ! preg_match('~^https?://[^\s]+$~i', $value)) {
                throw new InvalidInput('The link must be a full address that starts with http:// or https://.', "options.{$name}", 'option_invalid');
            }

            return $value;
        };

        $tags = $request->options['tags'] ?? [];
        $tags = is_string($tags) ? explode(',', $tags) : $tags;

        if (! is_array($tags)) {
            throw new InvalidInput('Tags are a list of words.', 'options.tags', 'option_invalid');
        }

        $tags = array_values(array_filter(array_map(fn ($tag) => is_scalar($tag) ? trim(ltrim(trim((string) $tag), '#')) : '', $tags), fn (string $tag) => $tag !== ''));

        if (count($tags) > self::MAX_TAGS) {
            throw new InvalidInput('A Tumblr post can have at most '.self::MAX_TAGS.' tags.', 'options.tags', 'option_invalid');
        }

        foreach ($tags as $tag) {
            if (mb_strlen($tag) > self::MAX_TAG || str_contains($tag, ',')) {
                throw new InvalidInput('A Tumblr tag can be at most '.self::MAX_TAG.' characters and cannot hold a comma.', 'options.tags', 'option_invalid');
            }
        }

        return [
            'title' => $text('title', 250),
            'tags' => $tags,
            'link_url' => $url('link_url'),
            'link_title' => $text('link_title', 250),
            'link_description' => $text('link_description', 1000),
            'source_url' => $url('source_url'),
        ];
    }

    /**
     * What one Tumblr post takes: text, a link or media; up to 30 images
     * and at most one video. Said while planning.
     */
    private static function assertPublishable(PublishRequest $request): void
    {
        $megabytes = fn (int $bytes) => intdiv($bytes, 1_048_576);

        if (trim($request->text) === '' && $request->media === [] && ($request->options['link_url'] ?? '') === '') {
            throw new InvalidInput('A Tumblr post needs text, a link or media.', 'text', 'text_required');
        }

        foreach (self::textBlocks($request->text) as $block) {
            if (mb_strlen($block['text']) > self::MAX_BLOCK_TEXT) {
                throw new InvalidInput('A paragraph can be at most '.self::MAX_BLOCK_TEXT.' characters on Tumblr.', 'text', 'text_too_long');
            }
        }

        $videos = 0;

        foreach ($request->media as $media) {
            if ($media->isVideo()) {
                $videos++;

                if (! in_array($media->mimeType, self::VIDEO_TYPES, true)) {
                    throw new InvalidInput('Tumblr accepts MP4 and MOV video.', 'media', 'media_type_not_supported');
                }

                if ($media->sizeBytes !== null && $media->sizeBytes > self::MAX_VIDEO_BYTES) {
                    throw new InvalidInput('This video is too large for Tumblr (the limit is '.$megabytes(self::MAX_VIDEO_BYTES).' MB).', 'media', 'media_too_large');
                }

                if ($media->durationMs !== null && $media->durationMs > self::MAX_VIDEO_MS) {
                    throw new InvalidInput('Tumblr accepts video up to 10 minutes long.', 'media', 'media_too_long');
                }

                continue;
            }

            if (! in_array($media->mimeType, self::IMAGE_TYPES, true)) {
                throw new InvalidInput('Tumblr accepts JPEG, PNG, GIF and WebP images, and MP4 or MOV video.', 'media', 'media_type_not_supported');
            }

            if ($media->sizeBytes !== null && $media->sizeBytes > self::MAX_IMAGE_BYTES) {
                throw new InvalidInput('This image is too large for Tumblr (the limit is '.$megabytes(self::MAX_IMAGE_BYTES).' MB).', 'media', 'media_too_large');
            }
        }

        if ($videos > 1) {
            throw new InvalidInput('A Tumblr post can hold one video.', 'media', 'too_many_media');
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<array<string, mixed>>
     */
    private static function headBlocks(array $options): array
    {
        return ($options['title'] ?? null) === null ? [] : [['type' => 'text', 'subtype' => 'heading1', 'text' => $options['title']]];
    }

    /**
     * One text block per paragraph.
     *
     * @return list<array{type: string, text: string}>
     */
    private static function textBlocks(string $text): array
    {
        $blocks = [];

        foreach (preg_split('/\R{2,}/u', trim($text)) ?: [] as $paragraph) {
            if (trim($paragraph) !== '') {
                $blocks[] = ['type' => 'text', 'text' => trim($paragraph)];
            }
        }

        return $blocks;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<array<string, mixed>>
     */
    private static function linkBlocks(array $options): array
    {
        if (($options['link_url'] ?? null) === null) {
            return [];
        }

        return [array_filter([
            'type' => 'link',
            'url' => $options['link_url'],
            'title' => $options['link_title'] ?? null,
            'description' => $options['link_description'] ?? null,
        ], fn ($value) => $value !== null)];
    }

    /**
     * The text of a post's text blocks, to compare two posts by.
     *
     * @param  list<array<string, mixed>>  $blocks
     */
    private static function fingerprint(array $blocks): string
    {
        $texts = [];

        foreach ($blocks as $block) {
            if (($block['type'] ?? null) === 'text') {
                $texts[] = trim((string) ($block['text'] ?? ''));
            }
        }

        return implode("\n", $texts);
    }

    private function published(string $id, ChannelContext $ctx): StepResult
    {
        $name = (string) $ctx->meta('blog_name', '') ?: (string) $ctx->channel->handle;

        return StepResult::published($id, $name !== '' ? "https://www.tumblr.com/{$name}/{$id}" : null, ['id' => $id]);
    }

    private function api(string $url, ChannelContext $ctx): PendingRequest
    {
        return $this->http($url)->withToken($this->accessToken($ctx));
    }

    private function failure(Response $response): ConnectorException
    {
        $status = $response->status();
        $error = (array) ($response->json('errors.0') ?? []);
        $code = (int) ($error['code'] ?? 0);
        $detail = (string) ($error['detail'] ?? $error['title'] ?? $response->json('meta.msg') ?? '');

        if ($status === 401) {
            return new AuthExpired('Tumblr access expired or was revoked. Reconnect the channel.', 'token_revoked', 401);
        }

        // Daily limits of the account: posts, uploaded images, uploaded video.
        if ($status === 429 || in_array($code, [8004, 8011, 8023], true)) {
            return new RateLimited(
                in_array($code, [8004, 8011, 8023], true)
                    ? 'This Tumblr account has reached its daily limit. The post will be tried again later.'
                    : 'Tumblr is limiting requests. The post will be tried again.',
                self::retryAfter($response) ?? ($status === 429 ? null : 3600),
                $status,
            );
        }

        // Another video of the blog is still being converted.
        if ($code === 8010) {
            return new RateLimited('Tumblr is still converting an earlier video of this blog. The post will be tried again.', 300, $status);
        }

        if ($status === 404) {
            return new PermanentError('Tumblr could not find the blog (or the post).', 'destination_not_found', 404);
        }

        if ($status === 403) {
            return new PermanentError('Tumblr did not allow this'.($detail !== '' ? ': '.PlatformHttp::clip($detail) : '').'.', 'account_restricted', 403);
        }

        return PlatformHttp::failure($this->label(), $response, $detail);
    }

    /**
     * Seconds until the limit that ran out resets (Tumblr sends them per
     * hour and per day).
     */
    private static function retryAfter(Response $response): ?int
    {
        $waits = [];

        foreach (['Perday', 'Perhour'] as $window) {
            $reset = $response->header("X-Ratelimit-{$window}-Reset");

            if ($response->header("X-Ratelimit-{$window}-Remaining") === '0' && ctype_digit($reset)) {
                $waits[] = (int) $reset;
            }
        }

        return $waits === [] ? PlatformHttp::retryAfter($response) : max(1, max($waits));
    }
}
