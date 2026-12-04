<?php

namespace App\Connectors\LinkedIn;

use App\Connectors\Contracts\InboxSource;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\AppCredentialsError;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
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
use App\Connectors\Runtime\UploadWindow;
use App\Flows\Contracts\CommentsOnPosts;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * LinkedIn: the member's own profile and every Company Page they
 * administer, all on the one token of the sign-in (Posts API, versioned).
 *
 * Works today: connect (member + Pages as candidates), refresh when
 * LinkedIn issues a refresh token, health, text posts, link (article)
 * posts, one image, 2 to 20 images, one video (multi-part upload), one
 * document, delete.
 *
 * Most apps get no refresh token: the access token lasts 60 days and then
 * the channel has to be reconnected. An expired token is reported as
 * AuthExpired before LinkedIn is called.
 *
 * Disconnecting does not revoke the token: the member and their Pages share
 * it, so revoking for one channel would break the others.
 */
final class LinkedInConnector extends OAuth2Connector implements CommentsOnPosts, InboxSource, Publisher
{
    /** The first comment under a published post (CommentsOnPosts). */
    use LinkedInComments;

    /** Inbox (InboxSource): comments on the posts of a Company Page. */
    use LinkedInInbox;

    /** Used unless the admin set another one (`connectors.api_version`, YYYYMM). */
    public const DEFAULT_VERSION = '202610';

    /** LinkedIn cuts a video into parts of this size. */
    public const PART_BYTES = 4_194_304;

    /** Parts sent by one step: a crash repeats at most this much. */
    public const PARTS_PER_STEP = 4;

    private const API = 'https://api.linkedin.com';

    private const MAX_IMAGES = 20;

    private const MAX_IMAGE_BYTES = 20 * 1_048_576;

    private const MAX_VIDEO_BYTES = 500 * 1_048_576;

    private const MAX_VIDEO_MS = 1_800_000;

    private const MAX_DOCUMENT_BYTES = 100 * 1_048_576;

    private const MAX_ALT_TEXT = 4086;

    private const MAX_TITLE = 400;

    private const POLL_SECONDS = 15;

    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif'];

    private const DOCUMENT_TYPES = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    private const ORGANIZATION_SCOPES = ['w_organization_social', 'rw_organization_admin'];

    /** Roles that may post as the Page. */
    private const PAGE_ROLES = ['ADMINISTRATOR', 'CONTENT_ADMINISTRATOR', 'CONTENT_ADMIN', 'DIRECT_SPONSORED_CONTENT_POSTER'];

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->definition(),
            postTypes: [
                new PostType('feed', 'Post', textMax: 3000, mediaMax: self::MAX_IMAGES),
            ],
            features: ['firstComment' => true, 'thread' => false, 'deletePost' => true, 'nativeIdempotency' => false],
            inbox: $this->inboxManifest(),
            options: [
                new OptionField('visibility', 'Who can see it', OptionField::SELECT,
                    choices: ['PUBLIC' => 'Anyone', 'CONNECTIONS' => 'Connections only'],
                    help: 'Personal profiles only. A Page always posts publicly.'),
                new OptionField('link_url', 'Link', OptionField::URL, max: 2000,
                    help: 'Shown as a link card. Only for posts without media; LinkedIn does not build a preview from a link in the text.'),
                new OptionField('link_title', 'Link title', max: self::MAX_TITLE),
                new OptionField('link_description', 'Link description', OptionField::TEXTAREA, max: 4086),
                new OptionField('media_title', 'Document or video title', max: self::MAX_TITLE,
                    help: 'A document needs a title; "Document" is used when this is empty.'),
            ],
        );
    }

    /**
     * Apps without the Community Management API must not ask for Page
     * permissions: LinkedIn refuses the whole sign-in otherwise.
     */
    public function start(ConnectAttempt $attempt): ConnectChallenge
    {
        if ($attempt->app->get('pages') === 'off') {
            $attempt = new ConnectAttempt(
                $attempt->platform,
                $attempt->app,
                $attempt->redirectUri,
                $attempt->state,
                array_values(array_diff($attempt->scopes, [...self::ORGANIZATION_SCOPES, 'r_organization_social'])),
                $attempt->input,
                $attempt->pending,
            );
        }

        return parent::start($attempt);
    }

    public function health(ChannelContext $ctx): ChannelProfile
    {
        $token = $this->accessToken($ctx);
        $urn = (string) $ctx->channel->external_id;

        if (! str_starts_with($urn, 'urn:li:organization:')) {
            return $this->profile($token, $ctx->app);
        }

        $url = self::API.'/rest/organizations/'.rawurlencode(self::urnId($urn));
        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->get($url));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return self::organizationProfile($urn, (array) $response->json(), (string) $ctx->meta('member_urn', ''));
    }

    public function revoke(ChannelContext $ctx): void
    {
        // Deliberately nothing: see the class comment.
    }

    public function channelLimits(ChannelContext $ctx): array
    {
        return [];
    }

    public function plan(PublishRequest $request): StepPlan
    {
        self::options($request);

        $media = $request->media;
        $kind = self::kind($request);
        $steps = [];

        if ($kind === 'video') {
            $steps[] = new Step('media:0:init', payload: ['op' => 'video_init']);

            // A part can be sent again: the same bytes to the same address.
            for ($batch = 0; $batch < self::batches((int) $media[0]->sizeBytes); $batch++) {
                $steps[] = new Step("media:0:parts:{$batch}", payload: ['op' => 'video_parts', 'batch' => $batch]);
            }

            $steps[] = new Step('media:0:finalize', payload: ['op' => 'video_finalize']);
            $steps[] = new Step('media:0:ready', payload: ['op' => 'ready', 'resource' => 'videos']);
        } elseif ($kind === 'document') {
            $steps[] = new Step('media:0:upload', payload: ['op' => 'upload', 'media' => 0, 'resource' => 'documents']);
            $steps[] = new Step('media:0:ready', payload: ['op' => 'ready', 'resource' => 'documents']);
        } else {
            foreach (array_keys($media) as $position) {
                // Uploading twice only leaves an unused image behind.
                $steps[] = new Step("media:{$position}:upload", payload: ['op' => 'upload', 'media' => $position, 'resource' => 'images']);
            }
        }

        // Creating the post twice would post twice.
        $steps[] = new Step('create_post', repeatable: false, payload: ['op' => 'post']);

        return new StepPlan(...$steps);
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $op = (string) ($step->payload['op'] ?? '');
        $media = $request->media[(int) ($step->payload['media'] ?? 0)] ?? null;

        if ($op === 'post' && $step->key === 'create_post') {
            return $this->createPost($request, $ctx, $done);
        }

        if ($media === null) {
            throw new NotImplementedYet('LinkedIn', "the publishing step [{$step->key}]");
        }

        return match ($op) {
            'upload' => $this->upload((string) $step->payload['resource'], $media, $ctx),
            'video_init' => $this->initVideo($media, $ctx),
            'video_parts' => $this->uploadParts($media, $done->get('media:0:init'), (int) ($step->payload['batch'] ?? 0), self::batches((int) $media->sizeBytes), $ctx),
            'video_finalize' => $this->finalizeVideo($media, $done, $ctx),
            'ready' => $this->awaitReady((string) $step->payload['resource'], $done, $ctx),
            default => throw new NotImplementedYet('LinkedIn', "the publishing step [{$step->key}]"),
        };
    }

    /**
     * Did the post happen? The author's recent posts are read back and
     * compared by text. LinkedIn only allows that read with permissions
     * most apps do not have (`r_member_social` is restricted,
     * `r_organization_social` comes with the inbox); without them nobody
     * can tell.
     */
    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        $startedAt = $step->payload['started_at'] ?? null;

        if ($step->key !== 'create_post' || ! is_string($startedAt)) {
            return null;
        }

        $url = self::API.'/rest/posts';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)
            ->withHeaders(['X-RestLi-Method' => 'FINDER'])
            ->get($url, ['q' => 'author', 'author' => self::author($ctx), 'count' => 20, 'sortBy' => 'CREATED']));

        if (in_array($response->status(), [401, 429], true) || $response->serverError()) {
            throw $this->failure($response);
        }

        if ($response->failed() || ! is_array($response->json('elements'))) {
            return null;
        }

        $since = CarbonImmutable::parse($startedAt)->subMinutes(2)->getTimestampMs();
        $wanted = [trim($request->text), trim(self::littleText($request->text))];

        foreach ($response->json('elements') as $post) {
            if (is_string($post['id'] ?? null)
                && (int) ($post['createdAt'] ?? 0) >= $since
                && in_array(trim((string) ($post['commentary'] ?? '')), $wanted, true)) {
                return self::published($post['id']);
            }
        }

        return StepResult::absent();
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        $url = self::API.'/rest/posts/'.rawurlencode($externalId);

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->withHeaders(['X-RestLi-Method' => 'DELETE'])->delete($url));

        if ($response->failed() && $response->status() !== 404) {
            throw $this->failure($response);
        }
    }

    public function resources(string $kind, ChannelContext $ctx, array $params = []): array
    {
        return [];
    }

    /**
     * Posts API commentary is "little text": a reserved character that is
     * not escaped starts markup (and silently cuts the post). Mentions stay
     * plain text; hashtags become hashtag templates so they still link.
     */
    public static function littleText(string $text): string
    {
        // A whole URL (its # and _ stay text), a hashtag, or one reserved character.
        $pattern = '/(?:https?:\/\/|www\.)\S+|(?<![\p{L}\p{N}_\/=&])#(?=\p{N}*\p{L})([\p{L}\p{N}_]+)|[\\\\|{}@\[\]()<>#*_~]/iu';

        return preg_replace_callback($pattern, fn (array $match) => match (true) {
            isset($match[1]) => '{hashtag|\\#|'.$match[1].'}',
            // A URL is left as it is.
            strlen($match[0]) > 1 => $match[0],
            default => '\\'.$match[0],
        }, $text) ?? $text;
    }

    protected function platform(): string
    {
        return 'linkedin';
    }

    protected function authorizeUrl(AppCredentials $app): string
    {
        return 'https://www.linkedin.com/oauth/v2/authorization';
    }

    protected function tokenUrl(AppCredentials $app): string
    {
        return 'https://www.linkedin.com/oauth/v2/accessToken';
    }

    /**
     * The member, then every Page they may post as. A member who did not
     * grant (or whose app does not have) the Page permissions connects
     * their own profile only.
     */
    protected function accounts(TokenSet $tokens, array $scopes, AppCredentials $app): array
    {
        $token = (string) $tokens->accessToken;
        $member = $this->profile($token, $app);
        $accounts = [];

        if ($scopes === [] || in_array('w_member_social', $scopes, true)) {
            $accounts[] = new ConnectedAccount($member, $tokens, 'profile', $scopes);
        }

        if ($scopes === [] || in_array('w_organization_social', $scopes, true)) {
            foreach ($this->organizations($token, $app, $member->externalId) as $organization) {
                $accounts[] = new ConnectedAccount($organization, $tokens, 'page', $scopes);
            }
        }

        if ($accounts === []) {
            throw new InvalidInput('LinkedIn did not give Zenister permission to post for you or for a Page. Connect again and allow the permissions.', reason: 'permission_missing');
        }

        return $accounts;
    }

    protected function profile(string $accessToken, AppCredentials $app): ChannelProfile
    {
        $me = $this->getJson(self::API.'/v2/userinfo', $accessToken);
        $sub = (string) ($me['sub'] ?? '');
        $name = trim((string) ($me['name'] ?? '')) ?: trim(($me['given_name'] ?? '').' '.($me['family_name'] ?? ''));

        return new ChannelProfile(
            externalId: $sub !== '' ? "urn:li:person:{$sub}" : '',
            name: $name ?: 'LinkedIn member',
            avatarUrl: $me['picture'] ?? null,
            metadata: ['account_type' => 'member'],
        );
    }

    /**
     * A token LinkedIn will no longer take is not sent at all: without a
     * refresh token the only way forward is to reconnect.
     */
    protected function accessToken(ChannelContext $ctx): string
    {
        if ($ctx->tokens->isExpired(0) && ($ctx->tokens->refreshToken ?? '') === '') {
            throw new AuthExpired('LinkedIn access lasts 60 days and has run out. Reconnect the channel.', 'token_expired');
        }

        return parent::accessToken($ctx);
    }

    /**
     * @return list<ChannelProfile>
     */
    private function organizations(string $token, AppCredentials $app, string $memberUrn): array
    {
        $url = self::API.'/rest/organizationAcls';

        $response = PlatformHttp::send($this->label(), fn () => $this->versioned($url, $token, $app)
            ->withHeaders(['X-RestLi-Method' => 'FINDER'])
            ->get($url, ['q' => 'roleAssignee', 'state' => 'APPROVED', 'count' => 100]));

        if ($response->status() === 401 || $response->status() === 429 || $response->serverError()) {
            throw $this->failure($response);
        }

        // No access to Pages (the app lacks the product, or nothing was granted): the profile still connects.
        if ($response->failed()) {
            return [];
        }

        $urns = [];

        foreach ((array) $response->json('elements', []) as $acl) {
            $urn = $acl['organization'] ?? $acl['organizationTarget'] ?? null;

            if (is_string($urn) && in_array($acl['role'] ?? null, self::PAGE_ROLES, true)) {
                $urns[$urn] = true;
            }
        }

        $pages = [];

        foreach (array_keys($urns) as $urn) {
            $detail = self::API.'/rest/organizations/'.rawurlencode(self::urnId($urn));
            $organization = PlatformHttp::send($this->label(), fn () => $this->versioned($detail, $token, $app)->get($detail));

            $pages[] = self::organizationProfile($urn, $organization->successful() ? (array) $organization->json() : [], $memberUrn);
        }

        return $pages;
    }

    /**
     * @param  array<string, mixed>  $organization
     */
    private static function organizationProfile(string $urn, array $organization, string $memberUrn): ChannelProfile
    {
        $id = self::urnId($urn);
        $vanity = is_string($organization['vanityName'] ?? null) ? $organization['vanityName'] : null;

        return new ChannelProfile(
            externalId: $urn,
            name: (string) ($organization['localizedName'] ?? '') ?: "LinkedIn Page {$id}",
            handle: $vanity,
            profileUrl: 'https://www.linkedin.com/company/'.($vanity ?? $id).'/',
            metadata: ['account_type' => 'organization', 'member_urn' => $memberUrn],
        );
    }

    private static function urnId(string $urn): string
    {
        return (string) last(explode(':', $urn));
    }

    private static function author(ChannelContext $ctx): string
    {
        return (string) $ctx->channel->external_id;
    }

    private static function batches(int $bytes): int
    {
        return max(1, (int) ceil($bytes / (self::PART_BYTES * self::PARTS_PER_STEP)));
    }

    /**
     * What the post holds: text, article, image, images, video or document.
     *
     * @throws ConnectorException
     */
    private static function kind(PublishRequest $request): string
    {
        $media = $request->media;
        $megabytes = fn (int $bytes) => intdiv($bytes, 1_048_576);
        $documents = array_filter($media, fn (PublishMedia $file) => in_array($file->mimeType, self::DOCUMENT_TYPES, true));
        $videos = array_filter($media, fn (PublishMedia $file) => $file->isVideo());

        if ($media === []) {
            if (trim($request->text) === '' && ($request->options['link_url'] ?? '') === '') {
                throw new InvalidInput('A LinkedIn post needs text, a link or media.', 'text', 'text_required');
            }

            return ($request->options['link_url'] ?? '') === '' ? 'text' : 'article';
        }

        if (($request->options['link_url'] ?? '') !== '') {
            throw new InvalidInput('A LinkedIn post has either a link card or media, not both. Remove one.', 'options.link_url', 'option_invalid');
        }

        if (($documents !== [] || $videos !== []) && count($media) > 1) {
            throw new InvalidInput('On LinkedIn a video or a document must be the only file of a post.', 'media', 'media_mix_not_supported');
        }

        $file = $media[0];

        if ($documents !== []) {
            if ($file->sizeBytes !== null && $file->sizeBytes > self::MAX_DOCUMENT_BYTES) {
                throw new InvalidInput('LinkedIn accepts documents up to '.$megabytes(self::MAX_DOCUMENT_BYTES).' MB.', 'media', 'media_too_large');
            }

            return 'document';
        }

        if ($videos !== []) {
            if ($file->mimeType !== 'video/mp4') {
                throw new InvalidInput('LinkedIn accepts MP4 video.', 'media', 'media_type_not_supported');
            }

            if ($file->sizeBytes === null || $file->sizeBytes <= 0) {
                throw new InvalidInput('The size of this file is unknown. Upload it to the media library again.', 'media', 'media_not_ready');
            }

            if ($file->sizeBytes > self::MAX_VIDEO_BYTES) {
                throw new InvalidInput('This video is too large for LinkedIn (the limit is '.$megabytes(self::MAX_VIDEO_BYTES).' MB).', 'media', 'media_too_large');
            }

            if ($file->durationMs !== null && ($file->durationMs > self::MAX_VIDEO_MS || $file->durationMs < 3000)) {
                throw new InvalidInput('LinkedIn accepts video between 3 seconds and 30 minutes long.', 'media', 'media_too_long');
            }

            return 'video';
        }

        if (count($media) > self::MAX_IMAGES) {
            throw new InvalidInput('LinkedIn allows at most '.self::MAX_IMAGES.' images per post.', 'media', 'too_many_media');
        }

        foreach ($media as $image) {
            if (! in_array($image->mimeType, self::IMAGE_TYPES, true)) {
                throw new InvalidInput('LinkedIn accepts JPEG, PNG and GIF images, MP4 video, and PDF, Word or PowerPoint documents.', 'media', 'media_type_not_supported');
            }

            if ($image->sizeBytes !== null && $image->sizeBytes > self::MAX_IMAGE_BYTES) {
                throw new InvalidInput('This image is too large for LinkedIn (the limit is '.$megabytes(self::MAX_IMAGE_BYTES).' MB).', 'media', 'media_too_large');
            }

            if ($image->width !== null && $image->height !== null && $image->width * $image->height >= 36_152_320) {
                throw new InvalidInput('This image has too many pixels for LinkedIn. Use a smaller one.', 'media', 'media_too_large');
            }
        }

        return count($media) === 1 ? 'image' : 'images';
    }

    /**
     * The target's options, checked.
     *
     * @return array{visibility: string|null, link_url: string|null, link_title: string|null, link_description: string|null, media_title: string|null}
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
                throw new InvalidInput("This is too long for LinkedIn (at most {$max} characters).", "options.{$name}", 'option_invalid');
            }

            return $value;
        };

        $visibility = $request->options['visibility'] ?? null;

        if ($visibility !== null && $visibility !== '' && ! in_array($visibility, ['PUBLIC', 'CONNECTIONS'], true)) {
            throw new InvalidInput('Pick who can see the post from the list.', 'options.visibility', 'option_invalid');
        }

        $link = $text('link_url', 2000);

        if ($link !== null && ! preg_match('~^https?://[^\s]+$~i', $link)) {
            throw new InvalidInput('The link must be a full address that starts with http:// or https://.', 'options.link_url', 'option_invalid');
        }

        return [
            'visibility' => is_string($visibility) && $visibility !== '' ? $visibility : null,
            'link_url' => $link,
            'link_title' => $text('link_title', self::MAX_TITLE),
            'link_description' => $text('link_description', 4086),
            'media_title' => $text('media_title', self::MAX_TITLE),
        ];
    }

    /**
     * Images and documents: ask for an upload address, then PUT the file.
     */
    private function upload(string $resource, PublishMedia $media, ChannelContext $ctx): StepResult
    {
        $url = self::API."/rest/{$resource}?action=initializeUpload";

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, [
            'initializeUploadRequest' => ['owner' => self::author($ctx)],
        ]));

        $uploadUrl = $response->json('value.uploadUrl');
        $urn = $response->json($resource === 'images' ? 'value.image' : 'value.document');

        if ($response->failed() || ! is_string($uploadUrl) || ! is_string($urn)) {
            throw $this->failure($response);
        }

        $stream = MediaBytes::stream($media);

        try {
            $put = PlatformHttp::send($this->label(), fn () => $this->http($uploadUrl)
                ->timeout(UploadWindow::chunkTimeout())
                ->withToken($this->accessToken($ctx))
                ->withBody(Utils::streamFor($stream), $media->mimeType)
                ->put($uploadUrl));
        } catch (Throwable $e) {
            // After a request the HTTP client owns the stream and closes it; before one, nobody does.
            if (is_resource($stream)) {
                fclose($stream);
            }

            throw $e;
        }

        if ($put->failed()) {
            throw $this->uploadFailure($put);
        }

        return StepResult::done(['urn' => $urn]);
    }

    private function initVideo(PublishMedia $media, ChannelContext $ctx): StepResult
    {
        $url = self::API.'/rest/videos?action=initializeUpload';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, [
            'initializeUploadRequest' => [
                'owner' => self::author($ctx),
                'fileSizeBytes' => (int) $media->sizeBytes,
                'uploadCaptions' => false,
                'uploadThumbnail' => false,
            ],
        ]));

        $urn = $response->json('value.video');
        $instructions = $response->json('value.uploadInstructions');

        if ($response->failed() || ! is_string($urn) || ! is_array($instructions) || $instructions === []) {
            throw $this->failure($response);
        }

        usort($instructions, fn (array $a, array $b) => ($a['firstByte'] ?? 0) <=> ($b['firstByte'] ?? 0));

        return StepResult::done([
            'urn' => $urn,
            'token' => (string) ($response->json('value.uploadToken') ?? ''),
            'parts' => array_map(fn (array $part) => [
                'url' => (string) ($part['uploadUrl'] ?? ''),
                'first' => (int) ($part['firstByte'] ?? 0),
                'last' => (int) ($part['lastByte'] ?? 0),
            ], $instructions),
        ]);
    }

    /**
     * One batch of the parts LinkedIn asked for. The plan counts batches
     * from the file's size; should LinkedIn cut the file differently, the
     * last batch takes whatever is left.
     *
     * @param  array<string, mixed>  $init
     */
    private function uploadParts(PublishMedia $media, array $init, int $batch, int $batches, ChannelContext $ctx): StepResult
    {
        $parts = (array) ($init['parts'] ?? throw new PermanentError('The video upload to LinkedIn was not started. Try again.', 'media_rejected'));
        $first = $batch * self::PARTS_PER_STEP;
        $last = $batch === $batches - 1 ? count($parts) - 1 : min(count($parts), $first + self::PARTS_PER_STEP) - 1;
        $etags = [];

        for ($index = $first; $index <= $last; $index++) {
            $part = $parts[$index];
            $bytes = $media->bytes((int) $part['first'], (int) $part['last'] - (int) $part['first'] + 1);
            $url = (string) $part['url'];

            // The address is signed for this upload: no token goes with it.
            $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
                ->timeout(120)
                ->withBody($bytes, 'application/octet-stream')
                ->put($url));

            $etag = $response->header('ETag');

            // The signed addresses of a video upload run out: only a new upload gets new ones.
            if (in_array($response->status(), [403, 404, 410], true)) {
                throw new RestartPlan('media:0:init', 'LinkedIn closed the video upload before the whole video had arrived. Nothing was posted. Try again.', $response->status());
            }

            if ($response->failed() || $etag === '') {
                throw $this->uploadFailure($response);
            }

            $etags[] = $etag;
        }

        return StepResult::done(['etags' => $etags]);
    }

    private function finalizeVideo(PublishMedia $media, Checkpoint $done, ChannelContext $ctx): StepResult
    {
        $init = $done->get('media:0:init');
        $urn = (string) ($init['urn'] ?? throw new PermanentError('The video upload to LinkedIn was not started. Try again.', 'media_rejected'));
        $etags = [];

        for ($batch = 0; $batch < self::batches((int) $media->sizeBytes); $batch++) {
            $etags = [...$etags, ...(array) ($done->get("media:0:parts:{$batch}")['etags'] ?? [])];
        }

        $url = self::API.'/rest/videos?action=finalizeUpload';

        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, [
            'finalizeUploadRequest' => ['video' => $urn, 'uploadToken' => (string) ($init['token'] ?? ''), 'uploadedPartIds' => $etags],
        ]));

        // Finalizing twice is refused; a video that is already past the upload was finalized.
        if ($response->clientError() && ! in_array($response->status(), [401, 429], true)
            && in_array($this->status('videos', $urn, $ctx), ['PROCESSING', 'AVAILABLE'], true)) {
            return StepResult::done(['urn' => $urn]);
        }

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return StepResult::done(['urn' => $urn]);
    }

    /**
     * LinkedIn processes videos and documents after the upload: a post can
     * only use them once they are AVAILABLE.
     */
    private function awaitReady(string $resource, Checkpoint $done, ChannelContext $ctx): StepResult
    {
        $urn = (string) ($done->get($resource === 'videos' ? 'media:0:init' : 'media:0:upload')['urn']
            ?? throw new PermanentError('A file was not uploaded to LinkedIn. Try again.', 'media_rejected'));

        return match ($this->status($resource, $urn, $ctx, strict: true)) {
            'AVAILABLE' => StepResult::done(['urn' => $urn]),
            'PROCESSING_FAILED' => throw new PermanentError('LinkedIn could not process the '.($resource === 'videos' ? 'video' : 'document').'. Try another file.', 'media_rejected'),
            default => StepResult::wait(self::POLL_SECONDS),
        };
    }

    private function status(string $resource, string $urn, ChannelContext $ctx, bool $strict = false): ?string
    {
        $url = self::API."/rest/{$resource}/".rawurlencode($urn);
        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->get($url));

        if ($response->failed()) {
            if ($strict) {
                throw $this->failure($response);
            }

            return null;
        }

        return is_string($response->json('status')) ? $response->json('status') : null;
    }

    private function createPost(PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $options = self::options($request);
        $kind = self::kind($request);
        $author = self::author($ctx);
        $urn = fn (string $step) => (string) ($done->get($step)['urn'] ?? throw new PermanentError('A file was not uploaded to LinkedIn. Try again.', 'media_rejected'));
        $alt = fn (PublishMedia $media) => trim((string) $media->altText) === '' ? [] : ['altText' => mb_substr(trim((string) $media->altText), 0, self::MAX_ALT_TEXT)];

        $content = match ($kind) {
            'article' => ['article' => array_filter([
                'source' => $options['link_url'],
                'title' => $options['link_title'] ?? $options['link_url'],
                'description' => $options['link_description'],
            ], fn ($value) => $value !== null)],
            'image' => ['media' => ['id' => $urn('media:0:upload'), ...$alt($request->media[0])]],
            'images' => ['multiImage' => ['images' => array_map(
                fn (PublishMedia $media, int $position) => ['id' => $urn("media:{$position}:upload"), ...$alt($media)],
                $request->media,
                array_keys($request->media),
            )]],
            'video' => ['media' => ['id' => $urn('media:0:init'), ...($options['media_title'] !== null ? ['title' => $options['media_title']] : [])]],
            'document' => ['media' => ['id' => $urn('media:0:upload'), 'title' => $options['media_title'] ?? 'Document']],
            default => null,
        };

        $body = [
            'author' => $author,
            'commentary' => self::littleText($request->text),
            // A Page has no connections to limit a post to.
            'visibility' => str_starts_with($author, 'urn:li:organization:') ? 'PUBLIC' : ($options['visibility'] ?? 'PUBLIC'),
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => false,
            ...($content === null ? [] : ['content' => $content]),
        ];

        $url = self::API.'/rest/posts';
        $response = PlatformHttp::send($this->label(), fn () => $this->api($url, $ctx)->post($url, $body));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $id = $response->header('x-restli-id') ?: $response->header('x-linkedin-id') ?: (string) $response->json('id', '');

        if ($id === '') {
            // The post was accepted but cannot be named: never run this step again blindly.
            throw new TransientError('LinkedIn accepted the post but did not say which one it is.');
        }

        return self::published($id);
    }

    private static function published(string $urn): StepResult
    {
        return StepResult::published($urn, "https://www.linkedin.com/feed/update/{$urn}/", ['urn' => $urn]);
    }

    private function api(string $url, ChannelContext $ctx): PendingRequest
    {
        return $this->versioned($url, $this->accessToken($ctx), $ctx->app);
    }

    private function versioned(string $url, string $token, AppCredentials $app): PendingRequest
    {
        return $this->http($url)->withToken($token)->withHeaders([
            'LinkedIn-Version' => preg_match('/^\d{6}$/', (string) $app->apiVersion) ? (string) $app->apiVersion : self::DEFAULT_VERSION,
            'X-Restli-Protocol-Version' => '2.0.0',
        ]);
    }

    private function uploadFailure(Response $response): ConnectorException
    {
        $status = $response->status();

        return match (true) {
            $status === 401, $status === 429, $status >= 500 => PlatformHttp::failure($this->label(), $response),
            // A signed upload address that ran out. The step that asked for it asks again when it is retried.
            $status === 403 => new TransientError('LinkedIn no longer accepts this upload address. The upload will start again.', $status),
            default => new PermanentError("LinkedIn rejected the media upload (HTTP {$status}).", 'media_rejected', $status),
        };
    }

    private function failure(Response $response): ConnectorException
    {
        $status = $response->status();
        $body = (array) ($response->json() ?? []);
        $message = (string) ($body['message'] ?? $body['error_description'] ?? '');
        $code = (string) ($body['code'] ?? '');
        $serviceCode = (int) ($body['serviceErrorCode'] ?? 0);

        if ($status === 401 || in_array($code, ['REVOKED_ACCESS_TOKEN', 'EXPIRED_ACCESS_TOKEN'], true) || in_array($serviceCode, [65600, 65601], true)) {
            return new AuthExpired('LinkedIn access expired or was revoked. Reconnect the channel.', 'token_revoked', $status);
        }

        if ($status === 422 && stripos($message, 'duplicate') !== false) {
            return new PermanentError('LinkedIn does not allow posting the same content twice. Change the text and try again.', 'duplicate_content', 422);
        }

        if ($status === 403) {
            return new PermanentError('LinkedIn did not allow this account to post here'.($message !== '' ? ': '.PlatformHttp::clip($message) : '').'.', 'account_restricted', 403);
        }

        if ($status === 426) {
            return new AppCredentialsError('LinkedIn no longer supports the API version Zenister is set to. An administrator has to update the LinkedIn connector.', 426);
        }

        return PlatformHttp::failure($this->label(), $response, $message);
    }
}
