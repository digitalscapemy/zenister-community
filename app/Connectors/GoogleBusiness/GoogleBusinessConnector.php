<?php

namespace App\Connectors\GoogleBusiness;

use App\Connectors\Contracts\InboxSource;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\AppCredentialsError;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\QuotaExceeded;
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
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Google Business Profile locations.
 *
 * Works today: connect (every location of every account the Google login
 * manages is a candidate; the framework lets the person choose), refresh,
 * profile and health; local posts: an Update, an Event or an Offer, with
 * one photo Google fetches from our storage address, a call-to-action
 * button, and delete.
 *
 * Not built, and said so instead of faked: video in a post, alert posts.
 *
 * Google gives access to these APIs per project, on request: until it has
 * approved Zenister's Google project every call is refused (or allowed zero
 * requests a minute), which is reported as a problem of our own app, never
 * of the person's channel.
 *
 * Disconnecting does not revoke the Google grant: one login covers all of
 * its locations with the same grant, and revoking it for one would cut off
 * the others. The tokens are deleted on our side.
 *
 * Three hosts: account management v1 (accounts), business information v1
 * (locations) and the older My Business v4, the only one with local posts.
 */
final class GoogleBusinessConnector extends GoogleOAuthConnector implements InboxSource, Publisher
{
    /** Inbox (InboxSource): reviews of the location. */
    use GoogleBusinessInbox;

    private const ACCOUNTS_API = 'https://mybusinessaccountmanagement.googleapis.com/v1';

    private const INFO_API = 'https://mybusinessbusinessinformation.googleapis.com/v1';

    private const POSTS_API = 'https://mybusiness.googleapis.com/v4';

    private const READ_MASK = 'name,title,storefrontAddress,metadata,websiteUri';

    /** More than this from one login is not shown: nobody picks from a longer list. */
    private const MAX_LOCATIONS = 500;

    public const CALL_TO_ACTIONS = [
        'BOOK' => 'Book',
        'ORDER' => 'Order online',
        'SHOP' => 'Buy',
        'LEARN_MORE' => 'Learn more',
        'SIGN_UP' => 'Sign up',
        'CALL' => 'Call now',
    ];

    private const MAX_SUMMARY = 1500;

    private const MAX_EVENT_TITLE = 58;

    private const MAX_COUPON_CODE = 58;

    private const MAX_TERMS = 5000;

    private const MAX_URL = 2048;

    private const PHOTO_TYPES = ['image/jpeg', 'image/png'];

    private const MIN_PHOTO_BYTES = 10 * 1024;

    private const MAX_PHOTO_BYTES = 5 * 1024 * 1024;

    private const MIN_PHOTO_EDGE = 250;

    private const TOPICS = ['update' => 'STANDARD', 'event' => 'EVENT', 'offer' => 'OFFER'];

    protected string $kind = 'location';

    protected function platform(): string
    {
        return 'google_business';
    }

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: $this->definition(),
            postTypes: [
                new PostType('update', 'Update', textMax: self::MAX_SUMMARY, textRequired: true, mediaMax: 1),
                new PostType('event', 'Event', textMax: self::MAX_SUMMARY, mediaMax: 1),
                new PostType('offer', 'Offer', textMax: self::MAX_SUMMARY, mediaMax: 1),
            ],
            features: ['firstComment' => false, 'thread' => false, 'deletePost' => true, 'nativeIdempotency' => false],
            connectHelp: 'You will sign in with the Google account that manages the Business Profile, then choose the locations to connect.',
            helpUrl: 'https://support.google.com/business/answer/7342169',
            inbox: $this->inboxManifest(),
            options: [
                new OptionField('cta_type', 'Button', OptionField::SELECT, choices: self::CALL_TO_ACTIONS,
                    help: 'Updates and events. "Call now" uses the phone number of the location. Offers show their own "View offer" button.'),
                new OptionField('cta_url', 'Button link', OptionField::URL, max: self::MAX_URL, help: 'Needed for every button except "Call now".'),
                new OptionField('event_title', 'Event or offer title', max: self::MAX_EVENT_TITLE, help: 'Events and offers.'),
                new OptionField('event_start', 'Starts', OptionField::DATETIME, help: 'Events and offers. In the local time of the location; the time of day may be left out.'),
                new OptionField('event_end', 'Ends', OptionField::DATETIME, help: 'Events and offers.'),
                new OptionField('coupon_code', 'Coupon code', max: self::MAX_COUPON_CODE, help: 'Offers only.'),
                new OptionField('redeem_url', 'Link to redeem the offer', OptionField::URL, max: self::MAX_URL, help: 'Offers only.'),
                new OptionField('terms', 'Terms and conditions', OptionField::TEXTAREA, max: self::MAX_TERMS, help: 'Offers only.'),
                new OptionField('language_code', 'Language', max: 10, help: 'A language code like "en" or "ms". English when left empty.'),
            ],
        );
    }

    public function health(ChannelContext $ctx): ChannelProfile
    {
        $url = self::INFO_API.'/'.self::locationName($ctx);

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)
            ->withToken($this->accessToken($ctx))
            ->get($url, ['readMask' => self::READ_MASK]));

        if (in_array($response->status(), [403, 404], true) && ! self::apiNotApproved($response)) {
            throw new AuthExpired('This location is no longer managed by the connected Google account. Reconnect it with the account that manages it.', 'account_mismatch', $response->status());
        }

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return self::locationProfile((array) $response->json(), (string) $ctx->meta('account', ''), $ctx->meta('account_name'));
    }

    public function revoke(ChannelContext $ctx): void
    {
        // On purpose nothing: see the class comment. One Google grant serves every
        // location of the login, and a connector cannot see the other channels.
    }

    public function channelLimits(ChannelContext $ctx): array
    {
        return [];
    }

    public function plan(PublishRequest $request): StepPlan
    {
        self::localPost($request);

        // Creating a post twice makes two posts: after an unknown outcome the engine asks `reconcile()`.
        return new StepPlan(new Step('create_local_post', repeatable: false));
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        if ($step->key !== 'create_local_post') {
            throw new NotImplementedYet('Google Business', "the publishing step [{$step->key}]");
        }

        $url = self::POSTS_API.'/'.self::postsParent($ctx).'/localPosts';
        $body = self::localPost($request);

        foreach ($request->media as $photo) {
            if (! str_starts_with($photo->url, 'https://')) {
                throw new AppCredentialsError('Google fetches the photo from our media storage, which must have a public HTTPS address. That is not set up yet.');
            }
        }

        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->withToken($this->accessToken($ctx))->post($url, $body));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        return self::result((array) $response->json())
            ?? throw new TransientError('Google accepted the post but did not say which one it made.');
    }

    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        if ($step->key !== 'create_local_post') {
            return null;
        }

        try {
            $startedAt = CarbonImmutable::parse((string) ($step->payload['started_at'] ?? ''));
        } catch (Throwable) {
            return null;
        }

        $wanted = self::localPost($request);
        $url = self::POSTS_API.'/'.self::postsParent($ctx).'/localPosts';

        // Newest first. A post we made since the step started is on the first page.
        $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->withToken($this->accessToken($ctx))->get($url, ['pageSize' => 20]));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        foreach ((array) $response->json('localPosts', []) as $post) {
            if (! is_array($post) || ! is_string($post['createTime'] ?? null)) {
                continue;
            }

            try {
                $createdAt = CarbonImmutable::parse($post['createTime']);
            } catch (Throwable) {
                continue;
            }

            // A minute of slack for clocks that do not agree.
            if ($createdAt->lt($startedAt->subMinute())) {
                continue;
            }

            if (($post['topicType'] ?? null) === $wanted['topicType']
                && trim((string) ($post['summary'] ?? '')) === trim((string) ($wanted['summary'] ?? ''))
                && (string) ($post['event']['title'] ?? '') === (string) ($wanted['event']['title'] ?? '')) {
                return self::result($post);
            }
        }

        return StepResult::absent();
    }

    public function delete(string $externalId, ChannelContext $ctx): void
    {
        if (! preg_match('~^accounts/[\w-]+/locations/[\w-]+/localPosts/[\w-]+$~', $externalId)) {
            throw new InvalidInput('That is not a Google Business post.', reason: 'not_found');
        }

        $url = self::POSTS_API.'/'.$externalId;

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
     * The LocalPost to create. Pure, and it is where a post is checked:
     * `plan()` calls it so a problem is caught before scheduling.
     *
     * @return array<string, mixed>
     */
    private static function localPost(PublishRequest $request): array
    {
        $topic = self::TOPICS[$request->postType]
            ?? throw new NotImplementedYet('Google Business', "the post type [{$request->postType}]");

        $options = $request->options;
        $text = trim($request->text);

        if (mb_strlen($text) > self::MAX_SUMMARY) {
            throw new InvalidInput('A Google Business post can be at most '.self::MAX_SUMMARY.' characters.', 'text', 'text_too_long');
        }

        if ($topic === 'STANDARD' && $text === '') {
            throw new InvalidInput('An update needs text.', 'text', 'text_required');
        }

        $language = $options['language_code'] ?? 'en';

        if (! is_string($language) || ! preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $language)) {
            throw new InvalidInput('Use a language code like "en" or "ms".', 'options.language_code', 'option_invalid');
        }

        $post = array_filter([
            'languageCode' => $language,
            'topicType' => $topic,
            'summary' => $text,
        ], fn ($value) => $value !== '');

        $photo = self::photo($request);

        if ($photo !== null) {
            $post['media'] = [['mediaFormat' => 'PHOTO', 'sourceUrl' => $photo->url]];
        }

        $button = self::callToAction($options, $topic);

        if ($button !== null) {
            $post['callToAction'] = $button;
        }

        if ($topic !== 'STANDARD') {
            $post['event'] = self::event($options, $topic);
        }

        if ($topic === 'OFFER') {
            $offer = self::offer($options);

            if ($offer !== []) {
                $post['offer'] = $offer;
            }
        } elseif (array_filter([$options['coupon_code'] ?? null, $options['redeem_url'] ?? null, $options['terms'] ?? null]) !== []) {
            throw new InvalidInput('A coupon code, a redeem link and terms belong to an offer. Post this as an Offer, or remove them.', 'post_type', 'option_invalid');
        }

        return $post;
    }

    private static function photo(PublishRequest $request): ?PublishMedia
    {
        if ($request->media === []) {
            return null;
        }

        if (count($request->media) > 1) {
            throw new InvalidInput('A Google Business post can have one photo.', 'media', 'too_many_media');
        }

        $photo = $request->media[0];

        if ($photo->isVideo()) {
            throw new NotImplementedYet('Google Business', 'video in a post');
        }

        if (! in_array($photo->mimeType, self::PHOTO_TYPES, true)) {
            throw new InvalidInput('Google Business accepts JPEG and PNG photos.', 'media', 'media_type_not_supported');
        }

        if ($photo->sizeBytes !== null && $photo->sizeBytes > self::MAX_PHOTO_BYTES) {
            throw new InvalidInput('Google Business accepts photos up to 5 MB.', 'media', 'media_too_large');
        }

        if ($photo->sizeBytes !== null && $photo->sizeBytes < self::MIN_PHOTO_BYTES) {
            throw new InvalidInput('Google Business needs a photo of at least 10 KB.', 'media', 'media_too_small');
        }

        if (($photo->width !== null && $photo->width < self::MIN_PHOTO_EDGE) || ($photo->height !== null && $photo->height < self::MIN_PHOTO_EDGE)) {
            throw new InvalidInput("Google Business needs a photo of at least 250 x 250 pixels. This one is {$photo->width} x {$photo->height}.", 'media', 'media_dimensions');
        }

        return $photo;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{actionType: string, url?: string}|null
     */
    private static function callToAction(array $options, string $topic): ?array
    {
        $type = $options['cta_type'] ?? null;

        if ($type === null || $type === '') {
            if (($options['cta_url'] ?? '') !== '') {
                throw new InvalidInput('Pick the button this link belongs to.', 'options.cta_type', 'option_required');
            }

            return null;
        }

        if (! is_string($type) || ! array_key_exists($type, self::CALL_TO_ACTIONS)) {
            throw new InvalidInput('That is not a Google Business button.', 'options.cta_type', 'option_invalid');
        }

        if ($topic === 'OFFER') {
            throw new InvalidInput('An offer shows its own "View offer" button. Remove the button, or use the redeem link.', 'options.cta_type', 'option_invalid');
        }

        // Google dials the number of the location itself.
        if ($type === 'CALL') {
            return ['actionType' => 'CALL'];
        }

        return ['actionType' => $type, 'url' => self::link($options['cta_url'] ?? null, 'options.cta_url', 'Add the link the button opens.')];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{title: string, schedule: array<string, array<string, int>>}
     */
    private static function event(array $options, string $topic): array
    {
        $what = $topic === 'OFFER' ? 'An offer' : 'An event';
        $title = $options['event_title'] ?? null;

        if (! is_string($title) || trim($title) === '') {
            throw new InvalidInput("{$what} needs a title.", 'options.event_title', 'option_required');
        }

        if (mb_strlen($title) > self::MAX_EVENT_TITLE) {
            throw new InvalidInput('The title can be at most '.self::MAX_EVENT_TITLE.' characters.', 'options.event_title', 'option_invalid');
        }

        $start = self::moment($options['event_start'] ?? null, 'options.event_start', "{$what} needs a start date.");
        $end = self::moment($options['event_end'] ?? null, 'options.event_end', "{$what} needs an end date.");

        // A day without a time lasts the whole day.
        if ([$end['date'], $end['time'] ?? [23, 59]] < [$start['date'], $start['time'] ?? [0, 0]]) {
            throw new InvalidInput('The end must be after the start.', 'options.event_end', 'option_invalid');
        }

        $schedule = [
            'startDate' => ['year' => $start['date'][0], 'month' => $start['date'][1], 'day' => $start['date'][2]],
            'endDate' => ['year' => $end['date'][0], 'month' => $end['date'][1], 'day' => $end['date'][2]],
        ];

        // Google takes times only as a pair.
        if (isset($start['time']) || isset($end['time'])) {
            $schedule['startTime'] = self::timeOfDay($start['time'] ?? [0, 0]);
            $schedule['endTime'] = self::timeOfDay($end['time'] ?? [23, 59]);
        }

        return ['title' => trim($title), 'schedule' => $schedule];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, string>
     */
    private static function offer(array $options): array
    {
        $offer = [];
        $code = $options['coupon_code'] ?? '';
        $terms = $options['terms'] ?? '';

        if (! is_string($code) || mb_strlen($code) > self::MAX_COUPON_CODE) {
            throw new InvalidInput('A coupon code can be at most '.self::MAX_COUPON_CODE.' characters.', 'options.coupon_code', 'option_invalid');
        }

        if (! is_string($terms) || mb_strlen($terms) > self::MAX_TERMS) {
            throw new InvalidInput('The terms can be at most '.self::MAX_TERMS.' characters.', 'options.terms', 'option_invalid');
        }

        if (trim($code) !== '') {
            $offer['couponCode'] = trim($code);
        }

        if (($options['redeem_url'] ?? '') !== '') {
            $offer['redeemOnlineUrl'] = self::link($options['redeem_url'], 'options.redeem_url', 'That is not a link.');
        }

        if (trim($terms) !== '') {
            $offer['termsConditions'] = trim($terms);
        }

        return $offer;
    }

    private static function link(mixed $value, string $field, string $missing): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidInput($missing, $field, 'option_required');
        }

        $value = trim($value);

        if (strlen($value) > self::MAX_URL || ! preg_match('~^https?://[^\s/]+\.[^\s]+$~i', $value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            throw new InvalidInput('Enter a full link, starting with https://.', $field, 'option_invalid');
        }

        return $value;
    }

    /**
     * "2026-12-01" or "2026-12-01T18:30" (the local time of the location).
     *
     * @return array{date: array{0: int, 1: int, 2: int}, time?: array{0: int, 1: int}}
     */
    private static function moment(mixed $value, string $field, string $missing): array
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidInput($missing, $field, 'option_required');
        }

        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::\d{2})?)?$/', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidInput('Use a date like 2026-12-01, or a date and time like 2026-12-01T18:30.', $field, 'option_invalid');
        }

        $moment = ['date' => [(int) $m[1], (int) $m[2], (int) $m[3]]];

        if (isset($m[4], $m[5]) && $m[4] !== '') {
            if ((int) $m[4] > 23 || (int) $m[5] > 59) {
                throw new InvalidInput('Use a time of day like 18:30.', $field, 'option_invalid');
            }

            $moment['time'] = [(int) $m[4], (int) $m[5]];
        }

        return $moment;
    }

    /**
     * @param  array{0: int, 1: int}  $time
     * @return array{hours: int, minutes: int, seconds: int, nanos: int}
     */
    private static function timeOfDay(array $time): array
    {
        return ['hours' => $time[0], 'minutes' => $time[1], 'seconds' => 0, 'nanos' => 0];
    }

    /**
     * What a LocalPost Google returned means for the target.
     *
     * @param  array<string, mixed>  $post
     */
    private static function result(array $post): ?StepResult
    {
        $name = $post['name'] ?? null;

        if (! is_string($name) || $name === '') {
            return null;
        }

        $state = (string) ($post['state'] ?? '');

        if ($state === 'REJECTED') {
            throw new PermanentError('Google rejected this post under its content policy (a phone number in the text and prohibited content are common reasons). Change it and post again.', 'platform_rejected');
        }

        // PROCESSING = Google is still reviewing it; it goes live by itself when approved.
        return StepResult::published($name, is_string($post['searchUrl'] ?? null) ? $post['searchUrl'] : null, ['state' => $state]);
    }

    /**
     * Google's error body (`error.status`, `error.details`), in the
     * engine's terms.
     */
    private function failure(Response $response): ConnectorException
    {
        $status = $response->status();
        $code = (string) ($response->json('error.status') ?? '');
        $message = (string) ($response->json('error.message') ?? '');
        $detail = '';

        foreach ((array) $response->json('error.details', []) as $entry) {
            foreach ((array) ($entry['errorDetails'] ?? []) as $item) {
                if (is_string($item['message'] ?? null) && $item['message'] !== '') {
                    $detail = $item['message'];

                    break 2;
                }
            }
        }

        $detail = PlatformHttp::clip($detail !== '' ? $detail : $message);

        return match (true) {
            self::apiNotApproved($response) => new AppCredentialsError('Google has not approved Zenister for the Business Profile APIs yet (or they are not switched on for our Google project). This is on our side; an administrator has to request access.', $status),
            $status === 401 || $code === 'UNAUTHENTICATED' => new AuthExpired('Google no longer accepts this connection. Reconnect the location.', 'token_revoked', $status),
            $status === 429 || $code === 'RESOURCE_EXHAUSTED' => new QuotaExceeded('Zenister has used up its Google Business allowance for the moment. It will be tried again.', PlatformHttp::retryAfter($response) ?? 60, $status),
            // Not "reconnect": Google also says 403 for a location that is not verified or may not have posts. Health checks who manages it.
            $status === 403 || $code === 'PERMISSION_DENIED' => new PermanentError('Google did not allow this for the location'.($detail !== '' ? ": {$detail}" : '').'. Check that the location is verified and that the connected Google account still manages it.', 'permission_missing', $status),
            $status === 404 => new PermanentError('Google does not know this location or post any more.', 'not_found', $status),
            $status >= 500 || $status === 408 || $code === 'UNAVAILABLE' => new TransientError("Google Business is having problems (HTTP {$status}). Try again in a moment.", $status),
            default => new PermanentError('Google refused the post'.($detail !== '' ? ": {$detail}" : " (HTTP {$status})").'.', 'platform_rejected', $status),
        };
    }

    /**
     * Whether a refusal is about our Google project, not the person: the
     * API is switched off, or access was never granted (then the project's
     * quota is zero requests a minute).
     */
    private static function apiNotApproved(Response $response): bool
    {
        $message = (string) ($response->json('error.message') ?? '');
        $reasons = [];

        $zeroQuota = false;

        foreach ((array) $response->json('error.details', []) as $entry) {
            if (is_string($entry['reason'] ?? null)) {
                $reasons[] = $entry['reason'];
            }

            // The tell-tale of a project without access: a quota whose limit is 0.
            if ((string) ($entry['metadata']['quota_limit_value'] ?? '') === '0') {
                $zeroQuota = true;
            }
        }

        if (array_intersect($reasons, ['SERVICE_DISABLED', 'API_KEY_SERVICE_BLOCKED', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT_FOR_SERVICE']) !== []) {
            return true;
        }

        if (preg_match('/has not been used in project|it is disabled|is not enabled/i', $message)) {
            return true;
        }

        return $zeroQuota;
    }

    /**
     * "accounts/1/locations/2": what the v4 posts API wants.
     */
    private static function postsParent(ChannelContext $ctx): string
    {
        $account = (string) $ctx->meta('account', '');

        if (! preg_match('~^accounts/[\w-]+$~', $account)) {
            throw new AuthExpired('This location was connected without its Google Business account. Reconnect it.', 'account_mismatch');
        }

        return $account.'/'.self::locationName($ctx);
    }

    private static function locationName(ChannelContext $ctx): string
    {
        $name = (string) $ctx->meta('location', '');

        return preg_match('~^locations/[\w-]+$~', $name) ? $name : 'locations/'.rawurlencode((string) $ctx->channel->external_id);
    }

    /**
     * Every location of every account the login can manage.
     */
    protected function accounts(TokenSet $tokens, array $scopes, AppCredentials $app): array
    {
        $token = (string) $tokens->accessToken;
        $accounts = $this->pages($token, self::ACCOUNTS_API.'/accounts', 'accounts', ['pageSize' => 20]);

        if ($accounts === []) {
            throw new InvalidInput('This Google account does not manage any Business Profile. Sign in with the account that does.', reason: 'no_account');
        }

        $found = [];

        foreach ($accounts as $account) {
            $accountName = (string) ($account['name'] ?? '');

            if (! preg_match('~^accounts/[\w-]+$~', $accountName)) {
                continue;
            }

            $locations = $this->pages($token, self::INFO_API."/{$accountName}/locations", 'locations', ['readMask' => self::READ_MASK, 'pageSize' => 100]);

            foreach ($locations as $location) {
                $profile = self::locationProfile($location, $accountName, $account['accountName'] ?? null);

                // A location can be reachable through two accounts (its owner and a group): show it once.
                if ($profile->externalId === '' || isset($found[$profile->externalId]) || ($location['metadata']['isDisabled'] ?? false) === true) {
                    continue;
                }

                $found[$profile->externalId] = new ConnectedAccount($profile, $tokens, $this->kind, $scopes);

                if (count($found) >= self::MAX_LOCATIONS) {
                    break 2;
                }
            }
        }

        if ($found === []) {
            throw new InvalidInput('This Google account manages no Business Profile location yet. Add or claim one at business.google.com, then connect again.', reason: 'no_account');
        }

        return array_values($found);
    }

    protected function profile(string $accessToken, AppCredentials $app): ChannelProfile
    {
        // Health reads the channel's own location; this is only the base class' fallback.
        return $this->accounts(new TokenSet($accessToken), [], $app)[0]->profile;
    }

    /**
     * Follow `nextPageToken` until the list ends.
     *
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    private function pages(string $token, string $url, string $key, array $query): array
    {
        $items = [];
        $pageToken = null;

        for ($page = 0; $page < 25; $page++) {
            $response = PlatformHttp::send($this->label(), fn () => $this->http($url)->withToken($token)->get($url, array_filter([...$query, 'pageToken' => $pageToken])));

            if ($response->failed()) {
                throw $this->failure($response);
            }

            foreach ((array) $response->json($key, []) as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }

            $pageToken = $response->json('nextPageToken');

            if (! is_string($pageToken) || $pageToken === '' || count($items) >= self::MAX_LOCATIONS) {
                break;
            }
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $location
     */
    private static function locationProfile(array $location, string $account, mixed $accountName): ChannelProfile
    {
        $name = (string) ($location['name'] ?? '');
        $id = (string) preg_replace('~^locations/~', '', $name);
        $address = (array) ($location['storefrontAddress'] ?? []);
        $lines = array_filter([...array_map('strval', (array) ($address['addressLines'] ?? [])), (string) ($address['locality'] ?? '')]);
        $metadata = (array) ($location['metadata'] ?? []);

        return new ChannelProfile(
            externalId: $id,
            name: (string) ($location['title'] ?? '') ?: 'Location '.$id,
            // The address tells two branches with the same name apart.
            handle: $lines === [] ? null : implode(', ', $lines),
            profileUrl: is_string($metadata['mapsUri'] ?? null) ? $metadata['mapsUri'] : null,
            metadata: [
                'account' => $account,
                'account_name' => is_string($accountName) ? $accountName : null,
                'location' => $name,
                'place_id' => $metadata['placeId'] ?? null,
                'verified' => $metadata['hasVoiceOfMerchant'] ?? null,
                'website' => $location['websiteUri'] ?? null,
            ],
        );
    }
}
