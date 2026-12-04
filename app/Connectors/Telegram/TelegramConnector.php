<?php

namespace App\Connectors\Telegram;

use App\Connectors\ConnectorCatalog;
use App\Connectors\Contracts\AuthFlow;
use App\Connectors\Contracts\Connector;
use App\Connectors\Contracts\InboxSource;
use App\Connectors\Contracts\InboxWebhooks;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\AppCredentialsError;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\ConnectPending;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Manifest\OptionField;
use App\Connectors\Manifest\PostType;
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
use Illuminate\Support\Facades\Cache;

/**
 * Telegram channels and groups, through one bot shared by every workspace
 * (the superadmin's `bot_token`).
 *
 * Connecting: the person adds the bot to their chat as an administrator and
 * posts a one-time code there. Seeing the code in a chat, posted by one of
 * its administrators, is the proof that they control it.
 *
 * Works today: connect, profile and health, disconnect, and publishing:
 * a text message, one photo, video or GIF, or an album of up to 10 photos
 * and videos. Text of up to 1,024 characters is the caption of the media;
 * a longer text follows the media as a message of its own. A file small
 * enough for Telegram to fetch (5 MB for a photo, 20 MB otherwise) goes by
 * its address, a larger one is uploaded (up to 10 MB and 50 MB). Documents
 * and audio are not sent yet.
 *
 * A 401 from the Bot API means OUR bot token is wrong: it is reported as an
 * app credentials error and never marks a channel as needing a reconnect.
 */
final class TelegramConnector implements AuthFlow, Connector, InboxSource, InboxWebhooks, Publisher
{
    /** Inbox (InboxSource, InboxWebhooks): replies to the bot and mentions of it, in groups. */
    use TelegramInbox;

    public const UPDATE_TYPES = ['message', 'channel_post'];

    private const API = 'https://api.telegram.org';

    private const LABEL = 'Telegram';

    public const TEXT_MAX = 4096;

    /** Longest text that can be the caption of media; a longer one follows as its own message. */
    public const CAPTION_MAX = 1024;

    /** Most photos and videos in one album (`sendMediaGroup`). */
    public const ALBUM_MAX = 10;

    /** Telegram fetches a file from an address itself up to these sizes ... */
    public const URL_PHOTO_BYTES = 5 * 1024 * 1024;

    public const URL_FILE_BYTES = 20 * 1024 * 1024;

    /** ... and takes an upload from a bot up to these. */
    public const UPLOAD_PHOTO_BYTES = 10 * 1024 * 1024;

    public const UPLOAD_FILE_BYTES = 50 * 1024 * 1024;

    /** A photo's width and height together, and its longest side against its shortest. */
    private const PHOTO_MAX_SIDES = 10000;

    private const PHOTO_MAX_RATIO = 20;

    private const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    private const FILE_NAMES = ['image/jpeg' => 'photo.jpg', 'image/png' => 'photo.png', 'image/webp' => 'photo.webp', 'image/gif' => 'animation.gif', 'video/mp4' => 'video.mp4'];

    /** Seconds an upload may take. Kept below the engine's lease, so a slow upload ends before the target is claimed again. */
    private const UPLOAD_TIMEOUT = 100;

    /** How Telegram says it could not fetch a file from the address it was given. */
    private const FETCH_FAILED = '/failed to get HTTP URL content|wrong file identifier|wrong type of the web page content|wrong remote file|WEBPAGE_(CURL_FAILED|MEDIA_EMPTY)/i';

    /** No 0/O/1/I, so a code is easy to retype. */
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private ConnectorCatalog $catalog,
        private TelegramUpdates $updates,
    ) {}

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->catalog->get('telegram') ?? throw new \LogicException('Telegram is missing from the catalog.'),
            postTypes: [
                // Text or media: `plan()` asks for one of them. One photo, video or GIF, or an album.
                new PostType('feed', 'Message', textMax: self::TEXT_MAX, mediaMax: self::ALBUM_MAX),
            ],
            features: ['firstComment' => false, 'thread' => false, 'deletePost' => true, 'nativeIdempotency' => false],
            options: [
                new OptionField('silent', 'Send silently', OptionField::BOOLEAN, help: 'Members get the message without a notification sound.'),
                new OptionField('disable_link_preview', 'Hide link preview', OptionField::BOOLEAN, help: 'For a message without media: do not show a preview of the first link.'),
            ],
            connectHelp: 'Add the Zenister bot to your channel or group as an administrator, then post a one-time code there to prove it is yours.',
            inbox: $this->inboxManifest(),
        );
    }

    public function auth(): AuthFlow
    {
        return $this;
    }

    public function inputRules(): array
    {
        return [];
    }

    public function start(ConnectAttempt $attempt): ConnectChallenge
    {
        // Fail early when the admin has not set the bot up.
        $attempt->app->require('bot_token');

        $code = 'ZEN-';

        for ($i = 0; $i < 6; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }

        return ConnectChallenge::code(
            $code,
            pending: ['code' => $code],
            details: ['bot_username' => ltrim((string) $attempt->app->get('bot_username'), '@')],
        );
    }

    public function finish(ConnectAttempt $attempt, array $callback): array
    {
        $code = (string) ($attempt->pending['code'] ?? '');

        if ($code === '') {
            throw new InvalidInput('This code has expired. Start the Telegram connection again.', 'code', 'code_expired');
        }

        $sighting = $this->updates->find($code);

        if ($sighting === null) {
            $this->poll($attempt->app);
            $sighting = $this->updates->find($code);
        }

        if ($sighting === null) {
            throw new ConnectPending('We have not seen the code yet. Post it in your channel or group, wait a few seconds, then check again.');
        }

        $chatId = $sighting['chat_id'];

        if (! $this->postedByAdmin($attempt->app, $sighting)) {
            throw new InvalidInput('The code has to be posted by an administrator of the group.', 'code', 'not_admin');
        }

        $profile = $this->chat($attempt->app, $chatId, connecting: true);

        if ($sighting['message_id'] > 0) {
            // Tidy up the proof message. It does not matter if the bot may not delete.
            rescue(fn () => $this->call($attempt->app, 'deleteMessage', ['chat_id' => $chatId, 'message_id' => $sighting['message_id']]), report: false);
        }

        $this->updates->forget($code);

        return [new ConnectedAccount(
            $profile,
            new TokenSet,
            $sighting['chat_type'] === 'channel' ? 'channel' : 'group',
        )];
    }

    public function refresh(ChannelContext $ctx): TokenSet
    {
        throw new NotImplementedYet(self::LABEL, 'refreshing a token (the shared bot has none per channel)');
    }

    public function revoke(ChannelContext $ctx): void
    {
        // The bot stays in the chat: another workspace may have connected the same one.
    }

    public function health(ChannelContext $ctx): ChannelProfile
    {
        return $this->chat($ctx->app, $ctx->channel->external_id, connecting: false);
    }

    public function channelLimits(ChannelContext $ctx): array
    {
        return [];
    }

    public function plan(PublishRequest $request): StepPlan
    {
        self::assertPublishable($request);

        // Every send posts: none of these steps may run twice.
        if ($request->media === []) {
            return StepPlan::single('send_message', repeatable: false);
        }

        // Text too long for a caption follows the media as a message of its own.
        return self::captionFits($request->text)
            ? StepPlan::single('send_media', repeatable: false)
            : new StepPlan(new Step('send_media', repeatable: false), new Step('send_text', repeatable: false));
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        self::assertPublishable($request);

        $chatId = $ctx->channel->external_id;

        if ($step->key === 'send_message' && $request->media === []) {
            return $this->published($ctx, [$this->sendText($request, $ctx)]);
        }

        if ($step->key === 'send_media' && $request->media !== []) {
            $ids = $this->sendMedia($request, $ctx);

            return self::captionFits($request->text)
                ? $this->published($ctx, $ids)
                : StepResult::done(['chat_id' => $chatId, 'message_ids' => $ids]);
        }

        if ($step->key === 'send_text' && $request->media !== [] && ! self::captionFits($request->text)) {
            $media = array_values(array_map('intval', (array) ($done->get('send_media')['message_ids'] ?? [])));

            if ($media === []) {
                throw new PermanentError('The media of this post was not sent to Telegram. Try again.', 'media_rejected');
            }

            return $this->published($ctx, [...$media, $this->sendText($request, $ctx)]);
        }

        throw new NotImplementedYet(self::LABEL, "the publishing step [{$step->key}]");
    }

    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        // The Bot API cannot list a chat's messages, so an unknown outcome stays unknown.
        return null;
    }

    /**
     * A post can be several messages (an album, a text that followed it):
     * its ID names them all, and all are deleted.
     */
    public function delete(string $externalId, ChannelContext $ctx): void
    {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) last(explode(':', $externalId))))));

        if ($ids === []) {
            return;
        }

        $this->call(
            $ctx->app,
            count($ids) === 1 ? 'deleteMessage' : 'deleteMessages',
            ['chat_id' => $ctx->channel->external_id, ...(count($ids) === 1 ? ['message_id' => $ids[0]] : ['message_ids' => $ids])],
            channel: true,
        );
    }

    public function resources(string $kind, ChannelContext $ctx, array $params = []): array
    {
        return [];
    }

    /**
     * Whether the text can ride along as the caption of the media.
     * Telegram counts UTF-16 code units, so an emoji is two.
     */
    public static function captionFits(string $text): bool
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2) <= self::CAPTION_MAX;
    }

    /**
     * What one Telegram post takes: text or media; one photo, video or GIF,
     * or an album of 2 to 10 photos and videos. Said while planning, so it
     * is caught before scheduling.
     *
     * @throws InvalidInput
     */
    private static function assertPublishable(PublishRequest $request): void
    {
        $media = $request->media;

        if ($media === [] && trim($request->text) === '') {
            throw new InvalidInput('A Telegram message needs text or media.', 'text', 'text_required');
        }

        if (count($media) > self::ALBUM_MAX) {
            throw new InvalidInput('A Telegram album holds at most '.self::ALBUM_MAX.' photos and videos.', 'media', 'too_many_media');
        }

        foreach ($media as $file) {
            $kind = self::kind($file);

            if ($kind === null) {
                throw new InvalidInput('Telegram takes JPEG, PNG, WebP and GIF images and MP4 video here.', 'media', 'media_type_not_supported');
            }

            if ($kind === 'animation' && count($media) > 1) {
                throw new InvalidInput('On Telegram a GIF must be the only media of a post: an album holds photos and videos.', 'media', 'media_mix_not_supported');
            }

            $limit = $kind === 'photo' ? self::UPLOAD_PHOTO_BYTES : self::UPLOAD_FILE_BYTES;

            if ($file->sizeBytes !== null && $file->sizeBytes > $limit) {
                throw new InvalidInput('This file is too large for Telegram (the limit is '.intdiv($limit, 1_048_576).' MB for a '.($kind === 'photo' ? 'photo' : 'video or GIF').').', 'media', 'media_too_large');
            }

            if ($kind === 'photo' && $file->width !== null && $file->height !== null && $file->width > 0 && $file->height > 0) {
                if ($file->width + $file->height > self::PHOTO_MAX_SIDES) {
                    throw new InvalidInput('This photo is too large for Telegram: its width and height together may be at most '.self::PHOTO_MAX_SIDES.' pixels.', 'media', 'media_dimensions');
                }

                if (max($file->width, $file->height) / min($file->width, $file->height) > self::PHOTO_MAX_RATIO) {
                    throw new InvalidInput('This photo is too long or too wide for Telegram (at most '.self::PHOTO_MAX_RATIO.' to 1).', 'media', 'media_aspect_ratio');
                }
            }
        }
    }

    /**
     * How Telegram takes a file: photo, video or animation (GIF). Null = not at all.
     */
    private static function kind(PublishMedia $file): ?string
    {
        return match (true) {
            in_array($file->mimeType, self::PHOTO_TYPES, true) => 'photo',
            $file->mimeType === 'image/gif' => 'animation',
            $file->mimeType === 'video/mp4' => 'video',
            default => null,
        };
    }

    /**
     * Telegram fetches a small file from its address by itself; a larger
     * one has to be uploaded (a size that is not known is uploaded too).
     */
    private static function byUrl(PublishMedia $file): bool
    {
        $limit = self::kind($file) === 'photo' ? self::URL_PHOTO_BYTES : self::URL_FILE_BYTES;

        return $file->sizeBytes !== null && $file->sizeBytes > 0 && $file->sizeBytes <= $limit;
    }

    /**
     * Send the text of a post as a message; answers its message ID.
     */
    private function sendText(PublishRequest $request, ChannelContext $ctx): int
    {
        $message = (array) $this->call($ctx->app, 'sendMessage', array_filter([
            'chat_id' => $ctx->channel->external_id,
            'text' => $request->text,
            'disable_notification' => (bool) ($request->options['silent'] ?? false),
            'link_preview_options' => ($request->options['disable_link_preview'] ?? false) ? ['is_disabled' => true] : null,
        ], fn ($value) => $value !== null), channel: true);

        return (int) ($message['message_id'] ?? 0);
    }

    /**
     * Send the media of a post: one file with its own method, several as
     * an album. Small files go by address; when Telegram cannot fetch one,
     * the same send is made once more with every file uploaded. Telegram
     * answered "no" to the first, so nothing can be posted twice.
     *
     * @return list<int> The message IDs, in order.
     */
    private function sendMedia(PublishRequest $request, ChannelContext $ctx): array
    {
        $anyByUrl = (bool) array_filter($request->media, fn (PublishMedia $file) => self::byUrl($file));

        try {
            return $this->sendMediaOnce($request, $ctx, upload: false);
        } catch (PermanentError $e) {
            if (! $anyByUrl || preg_match(self::FETCH_FAILED, $e->getMessage()) !== 1) {
                throw $this->mediaRefused($e);
            }
        }

        try {
            return $this->sendMediaOnce($request, $ctx, upload: true);
        } catch (PermanentError $e) {
            throw $this->mediaRefused($e);
        }
    }

    /**
     * @param  bool  $upload  Upload every file, also those small enough to go by address.
     * @return list<int>
     */
    private function sendMediaOnce(PublishRequest $request, ChannelContext $ctx, bool $upload): array
    {
        $caption = self::captionFits($request->text) && trim($request->text) !== '' ? $request->text : null;
        $files = [];
        $streams = [];

        // The address of a file, or `attach://name` of an uploaded part.
        $source = function (PublishMedia $file, int $position, bool $attach) use ($upload, &$files, &$streams): mixed {
            if (! $upload && self::byUrl($file)) {
                return $file->url;
            }

            $stream = MediaBytes::stream($file);
            $streams[] = $stream;
            $name = "file{$position}";
            $files[$name] = [$stream, self::FILE_NAMES[$file->mimeType] ?? 'file', $file->mimeType];

            return $attach ? "attach://{$name}" : null;
        };

        $params = [
            'chat_id' => $ctx->channel->external_id,
            'disable_notification' => (bool) ($request->options['silent'] ?? false),
        ];

        try {
            if (count($request->media) === 1) {
                $file = $request->media[0];
                $kind = (string) self::kind($file);
                $address = $source($file, 0, attach: false);

                if ($address === null) {
                    // The file itself is the part named after the method's field.
                    $files = [$kind => $files['file0']];
                } else {
                    $params[$kind] = $address;
                }

                $result = $this->call($ctx->app, 'send'.ucfirst($kind), array_filter([
                    ...$params,
                    'caption' => $caption,
                    'supports_streaming' => $kind === 'video' ? true : null,
                    'width' => $kind === 'video' ? $file->width : null,
                    'height' => $kind === 'video' ? $file->height : null,
                    'duration' => $kind === 'video' && $file->durationMs !== null ? (int) round($file->durationMs / 1000) : null,
                ], fn ($value) => $value !== null), channel: true, files: $files);

                $messages = [(array) $result];
            } else {
                $album = [];

                foreach ($request->media as $position => $file) {
                    $album[] = array_filter([
                        'type' => self::kind($file),
                        'media' => $source($file, $position, attach: true),
                        // An album shows the caption of its first item as its own.
                        'caption' => $position === 0 ? $caption : null,
                        'supports_streaming' => self::kind($file) === 'video' ? true : null,
                    ], fn ($value) => $value !== null);
                }

                $messages = (array) $this->call($ctx->app, 'sendMediaGroup', [...$params, 'media' => $album], channel: true, files: $files);
            }
        } finally {
            foreach ($streams as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }

        $ids = [];

        foreach ($messages as $message) {
            if (is_array($message) && isset($message['message_id'])) {
                $ids[] = (int) $message['message_id'];
            }
        }

        if ($ids === []) {
            // Telegram said "ok" without naming a message: it may well be posted.
            throw new TransientError('Telegram did not say which message it posted. It will be looked at again.');
        }

        return $ids;
    }

    /**
     * A refused media send, in the terms the engine files under "this file".
     */
    private function mediaRefused(PermanentError $e): PermanentError
    {
        return $e->reason === 'platform_rejected'
            ? new PermanentError(str_replace('Telegram refused the request', 'Telegram did not accept the media', $e->getMessage()), 'media_rejected', $e->httpStatus)
            : $e;
    }

    /**
     * The result of the step that completes a post.
     *
     * @param  list<int>  $ids  Every message of the post, the first one first.
     */
    private function published(ChannelContext $ctx, array $ids): StepResult
    {
        $chatId = $ctx->channel->external_id;
        $username = $ctx->meta('username');

        return StepResult::published(
            "{$chatId}:".implode(',', $ids),
            is_string($username) && $username !== '' ? "https://t.me/{$username}/{$ids[0]}" : null,
            ['message_ids' => $ids],
        );
    }

    /**
     * Register the webhook Telegram sends updates to.
     *
     * @throws ConnectorException
     */
    public function setWebhook(AppCredentials $app, string $url): void
    {
        $this->call($app, 'setWebhook', array_filter([
            'url' => $url,
            'secret_token' => $app->get('webhook_secret'),
            'allowed_updates' => self::UPDATE_TYPES,
        ]));
    }

    /**
     * Pull new updates once. Only used while no webhook is registered:
     * Telegram answers 409 when one is, and then the webhook feeds the codes.
     */
    private function poll(AppCredentials $app): void
    {
        $lock = Cache::lock('telegram:updates:poll', 10);

        if (! $lock->get()) {
            return;
        }

        try {
            $updates = (array) $this->call($app, 'getUpdates', array_filter([
                'offset' => $this->updates->offset(),
                'timeout' => 0,
                'limit' => 100,
                'allowed_updates' => self::UPDATE_TYPES,
            ], fn ($value) => $value !== null));
        } catch (PermanentError) {
            // 409: a webhook is registered, so polling is not allowed.
            return;
        } finally {
            $lock->release();
        }

        $highest = null;

        foreach ($updates as $update) {
            if (is_array($update)) {
                $this->updates->ingest($update);
                $highest = max($highest ?? 0, (int) ($update['update_id'] ?? 0));
            }
        }

        if ($highest !== null) {
            $this->updates->rememberOffset($highest + 1);
        }
    }

    /**
     * A proof only counts when an administrator of the chat made it.
     *
     * @param  array{chat_id: string, chat_type: string, message_id: int, from_id: string|null, sender_chat_id: string|null}  $sighting
     */
    private function postedByAdmin(AppCredentials $app, array $sighting): bool
    {
        if ($sighting['chat_type'] === 'channel') {
            return true;
        }

        // An anonymous admin posts as the group itself.
        if ($sighting['sender_chat_id'] !== null) {
            return $sighting['sender_chat_id'] === $sighting['chat_id'];
        }

        if ($sighting['from_id'] === null) {
            return false;
        }

        try {
            $member = (array) $this->call($app, 'getChatMember', ['chat_id' => $sighting['chat_id'], 'user_id' => (int) $sighting['from_id']]);
        } catch (PermanentError) {
            return false;
        }

        return in_array($member['status'] ?? null, ['creator', 'administrator'], true);
    }

    /**
     * Read a chat and make sure the bot can post there.
     *
     * @param  bool  $connecting  Problems are the person's to fix now (InvalidInput) or mean the channel broke later (AuthExpired).
     */
    private function chat(AppCredentials $app, string $chatId, bool $connecting): ChannelProfile
    {
        $bot = (array) $this->call($app, 'getMe');
        $botName = '@'.($bot['username'] ?? ltrim((string) $app->get('bot_username'), '@'));

        try {
            $chat = (array) $this->call($app, 'getChat', ['chat_id' => $chatId]);
            $member = (array) $this->call($app, 'getChatMember', ['chat_id' => $chatId, 'user_id' => (int) ($bot['id'] ?? 0)]);
        } catch (PermanentError $e) {
            throw $this->cannotPost($connecting, "{$botName} is not in this chat any more. Add it back as an administrator.", 'bot_removed');
        }

        $type = (string) ($chat['type'] ?? '');
        $status = (string) ($member['status'] ?? '');

        $canPost = $type === 'channel'
            ? ($status === 'creator' || ($status === 'administrator' && ($member['can_post_messages'] ?? false) === true))
            : (in_array($status, ['creator', 'administrator', 'member'], true)
                || ($status === 'restricted' && ($member['can_send_messages'] ?? false) === true));

        if (! $canPost) {
            throw $this->cannotPost(
                $connecting,
                $type === 'channel'
                    ? "Make {$botName} an administrator of the channel with the \"Post messages\" permission."
                    : "{$botName} is not allowed to send messages in this group. Make it an administrator.",
                'permission_missing',
            );
        }

        $username = isset($chat['username']) ? (string) $chat['username'] : null;

        return new ChannelProfile(
            externalId: (string) ($chat['id'] ?? $chatId),
            name: (string) ($chat['title'] ?? '') ?: ($username ?? $chatId),
            handle: $username !== null ? "@{$username}" : null,
            // Chat photos are only reachable through URLs that contain the bot token.
            avatarUrl: null,
            profileUrl: $username !== null ? "https://t.me/{$username}" : null,
            metadata: ['chat_type' => $type, 'username' => $username],
        );
    }

    private function cannotPost(bool $connecting, string $message, string $reason): ConnectorException
    {
        return $connecting ? new InvalidInput($message, 'code', $reason) : new AuthExpired($message, $reason);
    }

    /**
     * Call a Bot API method and return its `result`.
     *
     * @param  array<string, mixed>  $params
     * @param  bool  $channel  The call acts on a connected chat: "bot was kicked" then means the channel needs attention.
     * @param  array<string, array{0: resource, 1: string, 2: string}>  $files  Part name => stream, file name and type, for an upload.
     *
     * @throws ConnectorException
     */
    private function call(AppCredentials $app, string $method, array $params = [], bool $channel = false, array $files = []): mixed
    {
        $url = self::API.'/bot'.$app->require('bot_token').'/'.$method;

        $response = PlatformHttp::send(self::LABEL, function () use ($url, $params, $files) {
            if ($files === []) {
                return PlatformHttp::client()->post($url, $params);
            }

            // An upload is a form: every value is text, lists and switches as JSON.
            $request = PlatformHttp::client()->timeout(self::UPLOAD_TIMEOUT);

            foreach ($files as $name => [$stream, $filename, $mime]) {
                $request = $request->attach($name, $stream, $filename, ['Content-Type' => $mime]);
            }

            return $request->post($url, array_map(fn (mixed $value) => is_scalar($value) && ! is_bool($value) ? (string) $value : (string) json_encode($value), $params));
        });

        if ($response->successful() && $response->json('ok') === true) {
            return $response->json('result');
        }

        $status = (int) ($response->json('error_code') ?? $response->status());
        $description = PlatformHttp::clip((string) $response->json('description', ''));

        throw match (true) {
            // Our bot token, shared by everyone: never the channel's fault.
            $status === 401, $status === 404 && $description === 'Not Found' => new AppCredentialsError('Telegram rejected the Zenister bot. This is on our side; an administrator has to fix the connector setup.', $status),
            $status === 429 => new RateLimited('Telegram is limiting requests. Try again later.', is_numeric($response->json('parameters.retry_after')) ? (int) $response->json('parameters.retry_after') : null),
            $status >= 500 => new TransientError("Telegram is having problems (HTTP {$status}). Try again in a moment.", $status),
            $channel && ($status === 403 || str_contains(strtolower($description), 'chat not found')) => new AuthExpired('The Zenister bot can no longer post in this chat. Add it back as an administrator.', 'bot_removed', $status),
            $status === 413 => new PermanentError('Telegram refused the request: the file is too large.', 'platform_rejected', $status),
            default => new PermanentError('Telegram refused the request'.($description !== '' ? ": {$description}" : '').'.', 'platform_rejected', $status),
        };
    }
}
