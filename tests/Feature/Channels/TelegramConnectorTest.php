<?php

use App\Actions\Channels\CheckChannelHealth;
use App\Connectors\ConnectorApps;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ErrorKind;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Connectors\Telegram\TelegramConnector;
use App\Connectors\Telegram\TelegramUpdates;
use App\Enums\ChannelStatus;
use App\Models\Channel;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Channels\RunsPublishers;

uses(ConnectsChannels::class, RunsPublishers::class);

const TG_TOKEN = '123456:AAE-fake-bot-token-0123456789';
const TG_API = 'https://api.telegram.org/bot'.TG_TOKEN;

beforeEach(function () {
    [$this->user, $this->team] = $this->workspace();
    $this->enableConnector('telegram', ['bot_token' => TG_TOKEN, 'bot_username' => 'ZenisterBot', 'webhook_secret' => 'hook-secret-0123456789']);
    $this->actingAs($this->user);
});

/**
 * Fake the Bot API. `$updates` is what getUpdates returns.
 *
 * @param  list<array<string, mixed>>  $updates
 * @param  array<string, mixed>  $overrides  Method name => response.
 */
function fakeTelegram(array $updates = [], array $overrides = []): void
{
    $ok = fn (mixed $result) => Http::response(['ok' => true, 'result' => $result]);

    Http::fake([
        TG_API.'/getUpdates' => $overrides['getUpdates'] ?? $ok($updates),
        TG_API.'/getMe' => $overrides['getMe'] ?? $ok(['id' => 777, 'is_bot' => true, 'username' => 'ZenisterBot']),
        TG_API.'/getChat' => $overrides['getChat'] ?? $ok(['id' => -1001234567890, 'type' => 'channel', 'title' => 'Ada Daily', 'username' => 'adadaily']),
        TG_API.'/getChatMember' => $overrides['getChatMember'] ?? $ok(['status' => 'administrator', 'can_post_messages' => true]),
        TG_API.'/deleteMessage' => $ok(true),
        TG_API.'/sendMessage' => $overrides['sendMessage'] ?? $ok(['message_id' => 55]),
    ]);
}

function startTelegram($test): string
{
    $test->post('/app/channels/connect/telegram')->assertRedirect()->assertSessionHasNoErrors();

    return session('connect.telegram.code');
}

function channelPost(string $code, int $updateId = 9001): array
{
    return ['update_id' => $updateId, 'channel_post' => [
        'message_id' => 12,
        'chat' => ['id' => -1001234567890, 'type' => 'channel', 'title' => 'Ada Daily', 'username' => 'adadaily'],
        'text' => "/connect {$code}",
    ]];
}

it('hands out a one-time code and shows it on the Channels screen', function () {
    $code = startTelegram($this);

    expect($code)->toMatch('/^ZEN-[A-HJ-NP-Z2-9]{6}$/');

    $this->get('/app/channels')->assertInertia(fn (Assert $page) => $page
        ->where('pendingCode.platform', 'telegram')
        ->where('pendingCode.code', $code)
        ->where('pendingCode.details.bot_username', 'ZenisterBot'));
});

it('waits while the code has not been posted', function () {
    startTelegram($this);
    fakeTelegram();

    $this->post('/app/channels/connect/telegram/verify')->assertSessionHasErrors('code');

    expect(Channel::query()->count())->toBe(0)
        ->and(session('connect.telegram.code'))->not->toBeNull();
});

it('connects the channel once the code was posted in it', function () {
    $code = startTelegram($this);
    fakeTelegram([channelPost($code)]);

    $this->post('/app/channels/connect/telegram/verify')
        ->assertRedirect('/app/channels')
        ->assertSessionHasNoErrors();

    $channel = Channel::query()->sole();

    expect($channel->platform)->toBe('telegram')
        ->and($channel->external_id)->toBe('-1001234567890')
        ->and($channel->kind)->toBe('channel')
        ->and($channel->name)->toBe('Ada Daily')
        ->and($channel->handle)->toBe('@adadaily')
        ->and($channel->avatar_url)->toBeNull()
        ->and($channel->metadata['username'])->toBe('adadaily')
        ->and($channel->credential->access_token)->toBeNull()
        ->and($channel->credential->refreshable)->toBeFalse()
        // The code is spent and the proof message tidied up.
        ->and(session('connect.telegram'))->toBeNull()
        ->and(app(TelegramUpdates::class)->find($code))->toBeNull()
        ->and(app(TelegramUpdates::class)->offset())->toBe(9002);

    Http::assertSent(fn (Request $request) => $request->url() === TG_API.'/deleteMessage' && $request['message_id'] === 12);
    Http::assertSent(fn (Request $request) => $request->url() === TG_API.'/getChatMember' && $request['user_id'] === 777);
});

it('does not accept a code that was posted for someone else', function () {
    startTelegram($this);
    fakeTelegram([channelPost('ZEN-ABCDEF')]);

    $this->post('/app/channels/connect/telegram/verify')->assertSessionHasErrors('code');

    expect(Channel::query()->count())->toBe(0);
});

it('only counts a code in a group when an administrator posted it', function (array $from, array $member, bool $connects) {
    $code = startTelegram($this);

    $update = ['update_id' => 1, 'message' => [
        'message_id' => 30,
        'chat' => ['id' => -100555, 'type' => 'supergroup', 'title' => 'Ada Team'],
        'text' => "/connect {$code}",
        ...$from,
    ]];

    fakeTelegram([$update], [
        'getChat' => Http::response(['ok' => true, 'result' => ['id' => -100555, 'type' => 'supergroup', 'title' => 'Ada Team']]),
        'getChatMember' => Http::sequence()
            ->push(['ok' => true, 'result' => $member])
            ->push(['ok' => true, 'result' => ['status' => 'administrator']]),
    ]);

    $response = $this->post('/app/channels/connect/telegram/verify');

    if ($connects) {
        $response->assertSessionHasNoErrors();
        expect(Channel::query()->sole()->kind)->toBe('group');
    } else {
        $response->assertSessionHasErrors('code');
        expect(Channel::query()->count())->toBe(0);
    }
})->with([
    'an administrator' => [['from' => ['id' => 42, 'is_bot' => false]], ['status' => 'administrator'], true],
    'the owner' => [['from' => ['id' => 42, 'is_bot' => false]], ['status' => 'creator'], true],
    'an ordinary member' => [['from' => ['id' => 43, 'is_bot' => false]], ['status' => 'member'], false],
]);

it('refuses a channel where the bot may not post', function () {
    $code = startTelegram($this);

    fakeTelegram([channelPost($code)], [
        'getChatMember' => Http::response(['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => false]]),
    ]);

    $this->post('/app/channels/connect/telegram/verify')->assertSessionHasErrors('code');

    expect(Channel::query()->count())->toBe(0);
});

it('takes codes from the bot webhook, checked by its secret token', function () {
    $code = startTelegram($this);
    $appId = app(ConnectorApps::class)->activeApp('telegram')->id;

    $this->postJson("/webhooks/platform/telegram/{$appId}", channelPost($code))->assertForbidden();
    $this->postJson("/webhooks/platform/telegram/{$appId}", channelPost($code), ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])->assertForbidden();

    expect(app(TelegramUpdates::class)->find($code))->toBeNull();

    $this->postJson("/webhooks/platform/telegram/{$appId}", channelPost($code), ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret-0123456789'])->assertOk();

    expect(app(TelegramUpdates::class)->find($code)['chat_id'])->toBe('-1001234567890');

    // With a webhook registered Telegram refuses polling; the buffered code is enough.
    fakeTelegram([], ['getUpdates' => Http::response(['ok' => false, 'error_code' => 409, 'description' => 'Conflict: can\'t use getUpdates method while webhook is active'], 409)]);

    $this->actingAs($this->user)->post('/app/channels/connect/telegram/verify')->assertSessionHasNoErrors();

    expect(Channel::query()->count())->toBe(1);
    Http::assertNotSent(fn (Request $request) => $request->url() === TG_API.'/getUpdates');
});

it('refuses the webhook when no secret is saved', function () {
    $this->enableConnector('telegram', ['bot_token' => TG_TOKEN, 'bot_username' => 'ZenisterBot']);

    $app = app(ConnectorApps::class)->activeApp('telegram');
    $app->update(['credentials' => ['bot_token' => TG_TOKEN, 'bot_username' => 'ZenisterBot']]);

    $this->postJson("/webhooks/platform/telegram/{$app->id}", channelPost('ZEN-ABCDEF'), ['X-Telegram-Bot-Api-Secret-Token' => ''])->assertForbidden();
    $this->postJson('/webhooks/platform/telegram/not-a-uuid', channelPost('ZEN-ABCDEF'))->assertForbidden();
});

it('treats a rejected bot token as our problem, never the channel\'s', function () {
    $channel = $this->channelWithTokens($this->team, 'telegram', new TokenSet, ['external_id' => '-1001234567890', 'kind' => 'channel']);

    fakeTelegram([], ['getMe' => Http::response(['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'], 401)]);

    $problem = app(CheckChannelHealth::class)->handle($channel);

    expect($problem->kind)->toBe(ErrorKind::AppCredentials)
        ->and($channel->fresh()->status)->toBe(ChannelStatus::Active)
        ->and($channel->fresh()->last_health_error)->not->toBeNull()
        ->and($problem->getMessage())->not->toContain(TG_TOKEN);
});

it('needs a reconnect when the bot was removed from the chat', function () {
    $channel = $this->channelWithTokens($this->team, 'telegram', new TokenSet, ['external_id' => '-1001234567890', 'kind' => 'channel']);

    fakeTelegram([], ['getChat' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400)]);

    app(CheckChannelHealth::class)->handle($channel);

    expect($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($channel->fresh()->status_reason)->toBe('bot_removed');

    // Adding the bot back heals the channel without a new connect.
    Http::swap(new Factory);
    fakeTelegram();

    expect(app(CheckChannelHealth::class)->handle($channel->fresh()))->toBeNull()
        ->and($channel->fresh()->status)->toBe(ChannelStatus::Active)
        ->and($channel->fresh()->status_reason)->toBeNull();
});

it('publishes a text message', function () {
    $channel = $this->channelWithTokens($this->team, 'telegram', new TokenSet, [
        'external_id' => '-1001234567890', 'kind' => 'channel', 'metadata' => ['username' => 'adadaily'],
    ]);
    $connector = app(TelegramConnector::class);
    $request = new PublishRequest('pt_7', 'Hello Telegram', options: ['silent' => true]);

    fakeTelegram();

    $step = $connector->plan($request)->steps[0];
    $result = $connector->run($step, $request, app(ChannelContexts::class)->for($channel), new Checkpoint);

    expect($step->repeatable)->toBeFalse()
        ->and($result->externalId)->toBe('-1001234567890:55')
        ->and($result->url)->toBe('https://t.me/adadaily/55');

    Http::assertSent(fn (Request $request) => $request->url() === TG_API.'/sendMessage'
        && $request['chat_id'] === '-1001234567890'
        && $request['text'] === 'Hello Telegram'
        && $request['disable_notification'] === true);
});

it('connects the channel, not its discussion group, when the post is copied there', function () {
    $code = startTelegram($this);

    // Telegram copies a channel post into the linked discussion group.
    $copy = ['update_id' => 9002, 'message' => [
        'message_id' => 400,
        'chat' => ['id' => -100777, 'type' => 'supergroup', 'title' => 'Ada Daily chat'],
        'sender_chat' => ['id' => -1001234567890, 'type' => 'channel'],
        'is_automatic_forward' => true,
        'text' => "/connect {$code}",
    ]];

    fakeTelegram([channelPost($code), $copy]);

    $this->post('/app/channels/connect/telegram/verify')->assertSessionHasNoErrors();

    expect(Channel::query()->sole()->external_id)->toBe('-1001234567890');
});

/*
| Media: one photo, video or GIF, or an album; the caption rules; by
| address or by upload.
*/

/**
 * A connected Telegram channel with a public username, and its context.
 */
function telegramTarget($test): array
{
    $channel = $test->channelWithTokens($test->team, 'telegram', new TokenSet, [
        'external_id' => '-1001234567890', 'kind' => 'channel', 'metadata' => ['username' => 'adadaily'],
    ]);

    return [app(TelegramConnector::class), $test->contextFor($channel)];
}

/**
 * Fake Bot API methods, keeping the body of every request as it was sent
 * (an uploaded file's stream is closed once the request is over).
 *
 * @param  array<string, mixed>  $methods  Method => result, or a list of [status, body] answers used in order.
 */
function fakeTelegramMedia(array $methods, array &$bodies): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();

    $fakes = [];

    foreach ($methods as $method => $answer) {
        // An object, so every method keeps a queue of its own.
        $queue = is_array($answer) && array_is_list($answer) && isset($answer[0]['status']) ? new ArrayObject($answer) : null;

        $fakes[TG_API.'/'.$method] = function (Request $request) use ($method, $answer, $queue, &$bodies) {
            $bodies[] = ['method' => $method, 'multipart' => $request->isMultipart(), 'body' => $request->body(), 'json' => $request->isMultipart() ? null : $request->data()];

            if ($queue !== null) {
                $left = $queue->getArrayCopy();
                $next = array_shift($left);
                $queue->exchangeArray($left);

                return Http::response($next['body'], $next['status']);
            }

            return Http::response(['ok' => true, 'result' => $answer]);
        };
    }

    Http::fake($fakes);
}

it('offers media in the manifest: an album of ten, text optional, and its two switches', function () {
    $manifest = app(TelegramConnector::class)->manifest()->toArray();

    expect($manifest['post_types'][0])->toMatchArray(['key' => 'feed', 'text_max' => 4096, 'text_required' => false, 'media_max' => 10])
        ->and(array_column($manifest['options'], 'type', 'name'))->toBe(['silent' => 'boolean', 'disable_link_preview' => 'boolean']);
});

it('plans one send for media with a caption, and a second for text that is too long for one', function () {
    $connector = app(TelegramConnector::class);
    $photo = $this->file('image/jpeg', size: 1024);
    $keys = fn (PublishRequest $request) => array_map(fn (Step $step) => [$step->key, $step->repeatable], $connector->plan($request)->steps);

    expect($keys(new PublishRequest('pt_1', 'Hello')))->toBe([['send_message', false]])
        ->and($keys(new PublishRequest('pt_1', str_repeat('a', 1024), [$photo])))->toBe([['send_media', false]])
        ->and($keys(new PublishRequest('pt_1', '', [$photo])))->toBe([['send_media', false]])
        ->and($keys(new PublishRequest('pt_1', str_repeat('a', 1025), [$photo])))->toBe([['send_media', false], ['send_text', false]])
        // Telegram counts an emoji as two: 512 of them fill a caption, one more does not fit.
        ->and(TelegramConnector::captionFits(str_repeat('😀', 512)))->toBeTrue()
        ->and(TelegramConnector::captionFits(str_repeat('😀', 513)))->toBeFalse();
});

it('says while planning what Telegram cannot take', function (Closure $media, string $text, string $reason, string $field) {
    try {
        app(TelegramConnector::class)->plan(new PublishRequest('pt_1', $text, $media($this)));
        $this->fail('The plan should have been refused.');
    } catch (InvalidInput $e) {
        expect($e->reason)->toBe($reason)->and($e->field)->toBe($field);
    }
})->with([
    'neither text nor media' => [fn ($t) => [], '  ', 'text_required', 'text'],
    'eleven files' => [fn ($t) => array_fill(0, 11, $t->file('image/jpeg', size: 10)), 'Hi', 'too_many_media', 'media'],
    'a GIF in an album' => [fn ($t) => [$t->file('image/gif', size: 10), $t->file('image/jpeg', size: 10)], 'Hi', 'media_mix_not_supported', 'media'],
    'a document' => [fn ($t) => [$t->file('application/pdf', size: 10)], 'Hi', 'media_type_not_supported', 'media'],
    'a MOV video' => [fn ($t) => [$t->file('video/quicktime', size: 10)], 'Hi', 'media_type_not_supported', 'media'],
    'a photo over 10 MB' => [fn ($t) => [$t->file('image/png', size: 10 * 1024 * 1024 + 1)], 'Hi', 'media_too_large', 'media'],
    'a video over 50 MB' => [fn ($t) => [$t->file('video/mp4', size: 50 * 1024 * 1024 + 1)], 'Hi', 'media_too_large', 'media'],
    'a photo with huge sides' => [fn ($t) => [$t->file('image/jpeg', width: 9000, height: 2000, size: 10)], 'Hi', 'media_dimensions', 'media'],
    'a photo like a ribbon' => [fn ($t) => [$t->file('image/jpeg', width: 4200, height: 200, size: 10)], 'Hi', 'media_aspect_ratio', 'media'],
]);

it('sends a small photo by its address, with the text as caption', function () {
    [$connector, $ctx] = telegramTarget($this);
    $bodies = [];
    fakeTelegramMedia(['sendPhoto' => ['message_id' => 60]], $bodies);

    $result = $this->runPlan($connector, new PublishRequest('pt_1', 'Morning <b>all</b>', [$this->file('image/jpeg', size: 4 * 1024 * 1024)], ['silent' => true]), $ctx);

    expect($result->status)->toBe(StepResult::PUBLISHED)
        ->and($result->externalId)->toBe('-1001234567890:60')
        ->and($result->url)->toBe('https://t.me/adadaily/60')
        ->and($bodies)->toHaveCount(1)
        // Telegram fetches it: nothing is uploaded.
        ->and($bodies[0]['multipart'])->toBeFalse()
        ->and($bodies[0]['json'])->toBe(['chat_id' => '-1001234567890', 'disable_notification' => true, 'photo' => 'https://media.zenister.test/med_1', 'caption' => 'Morning <b>all</b>']);
});

it('uploads a photo that is too large for Telegram to fetch', function () {
    [$connector, $ctx] = telegramTarget($this);
    $bodies = [];
    fakeTelegramMedia(['sendPhoto' => ['message_id' => 61]], $bodies);

    // Over 5 MB by its recorded size: Telegram will not fetch it from an address.
    $result = $this->runPlan($connector, new PublishRequest('pt_1', 'Big one', [$this->file('image/png', 'PNG-BYTES', size: 6 * 1024 * 1024)]), $ctx);

    expect($result->externalId)->toBe('-1001234567890:61')
        ->and($bodies[0]['multipart'])->toBeTrue()
        ->and($bodies[0]['body'])->toContain('name="photo"; filename="photo.png"')
        ->and($bodies[0]['body'])->toContain('PNG-BYTES')
        ->and($bodies[0]['body'])->toContain('Big one')
        ->and($bodies[0]['body'])->not->toContain('media.zenister.test');
});

it('sends a video and a GIF with their own methods', function () {
    [$connector, $ctx] = telegramTarget($this);
    $bodies = [];
    fakeTelegramMedia(['sendVideo' => ['message_id' => 62], 'sendAnimation' => ['message_id' => 63]], $bodies);

    $video = $this->runPlan($connector, new PublishRequest('pt_1', 'Watch', [$this->file('video/mp4', width: 1280, height: 720, durationMs: 12400, size: 15 * 1024 * 1024)]), $ctx);
    $gif = $this->runPlan($connector, new PublishRequest('pt_2', '', [$this->file('image/gif', size: 1024)]), $ctx);

    expect($video->externalId)->toBe('-1001234567890:62')
        ->and($bodies[0]['method'])->toBe('sendVideo')
        ->and($bodies[0]['json'])->toMatchArray(['video' => 'https://media.zenister.test/med_1', 'caption' => 'Watch', 'supports_streaming' => true, 'width' => 1280, 'height' => 720, 'duration' => 12])
        ->and($gif->externalId)->toBe('-1001234567890:63')
        ->and($bodies[1]['method'])->toBe('sendAnimation')
        ->and($bodies[1]['json'])->toHaveKey('animation')
        // No text: no caption at all.
        ->and($bodies[1]['json'])->not->toHaveKey('caption');
});

it('sends several photos and videos as one album, the caption on the first', function () {
    [$connector, $ctx] = telegramTarget($this);
    $bodies = [];
    fakeTelegramMedia(['sendMediaGroup' => [['message_id' => 70], ['message_id' => 71], ['message_id' => 72]]], $bodies);

    $result = $this->runPlan($connector, new PublishRequest('pt_1', 'Three things', [
        $this->file('image/jpeg', size: 1024, id: 'med_a'),
        // 30 MB: too large to be fetched, so this one is uploaded with the album.
        $this->file('video/mp4', 'VIDEO-BYTES', size: 30 * 1024 * 1024, id: 'med_b'),
        $this->file('image/webp', size: 2048, id: 'med_c'),
    ]), $ctx);

    preg_match('~name="media".*?\r\n\r\n(.*?)\r\n--~s', $bodies[0]['body'], $m);

    expect($result->externalId)->toBe('-1001234567890:70,71,72')
        ->and($result->url)->toBe('https://t.me/adadaily/70')
        ->and($bodies)->toHaveCount(1)
        ->and($bodies[0]['multipart'])->toBeTrue()
        ->and(json_decode($m[1], true))->toBe([
            ['type' => 'photo', 'media' => 'https://media.zenister.test/med_a', 'caption' => 'Three things'],
            ['type' => 'video', 'media' => 'attach://file1', 'supports_streaming' => true],
            ['type' => 'photo', 'media' => 'https://media.zenister.test/med_c'],
        ])
        ->and($bodies[0]['body'])->toContain('name="file1"; filename="video.mp4"')
        ->and($bodies[0]['body'])->toContain('VIDEO-BYTES');
});

it('sends an album of small files without uploading anything', function () {
    [$connector, $ctx] = telegramTarget($this);
    $bodies = [];
    fakeTelegramMedia(['sendMediaGroup' => [['message_id' => 70], ['message_id' => 71]]], $bodies);

    $this->runPlan($connector, new PublishRequest('pt_1', '', [$this->file('image/jpeg', size: 10, id: 'med_a'), $this->file('image/png', size: 10, id: 'med_b')]), $ctx);

    expect($bodies[0]['multipart'])->toBeFalse()
        ->and($bodies[0]['json']['media'])->toBe([
            ['type' => 'photo', 'media' => 'https://media.zenister.test/med_a'],
            ['type' => 'photo', 'media' => 'https://media.zenister.test/med_b'],
        ]);
});

it('sends text that is too long for a caption as a message after the media, and never sends the media twice', function () {
    [$connector, $ctx] = telegramTarget($this);
    $text = str_repeat('Long read. ', 120); // 1,320 characters
    $request = new PublishRequest('pt_1', $text, [$this->file('image/jpeg', size: 1024)], ['silent' => true]);
    $bodies = [];

    // The follow-up fails the first time.
    fakeTelegramMedia([
        'sendPhoto' => ['message_id' => 80],
        'sendMessage' => [['status' => 502, 'body' => ['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway']], ['status' => 200, 'body' => ['ok' => true, 'result' => ['message_id' => 81]]]],
    ], $bodies);

    try {
        $this->runPlan($connector, $request, $ctx);
        $this->fail('No error.');
    } catch (TransientError) {
        // The follow-up could not be sent yet.
    }

    // The media went out without a caption and is in the checkpoint.
    expect($bodies[0]['json'])->not->toHaveKey('caption')
        ->and($this->checkpoint->get('send_media'))->toBe(['chat_id' => '-1001234567890', 'message_ids' => [80]]);

    $result = $this->runPlan($connector, $request, $ctx, $this->checkpoint);

    // Both messages belong to the post; the link goes to the media.
    expect($result->externalId)->toBe('-1001234567890:80,81')
        ->and($result->url)->toBe('https://t.me/adadaily/80')
        ->and(array_column($bodies, 'method'))->toBe(['sendPhoto', 'sendMessage', 'sendMessage'])
        ->and($bodies[2]['json'])->toBe(['chat_id' => '-1001234567890', 'text' => $text, 'disable_notification' => true]);
});

it('uploads the file when Telegram cannot fetch it from its address', function () {
    [$connector, $ctx] = telegramTarget($this);
    $bodies = [];

    fakeTelegramMedia(['sendPhoto' => [
        ['status' => 400, 'body' => ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: failed to get HTTP URL content']],
        ['status' => 200, 'body' => ['ok' => true, 'result' => ['message_id' => 90]]],
    ]], $bodies);

    $result = $this->runPlan($connector, new PublishRequest('pt_1', 'Hi', [$this->file('image/jpeg', 'JPEG-BYTES', size: 1024)]), $ctx);

    expect($result->externalId)->toBe('-1001234567890:90')
        ->and($bodies)->toHaveCount(2)
        ->and($bodies[0]['multipart'])->toBeFalse()
        ->and($bodies[1]['multipart'])->toBeTrue()
        ->and($bodies[1]['body'])->toContain('JPEG-BYTES');
});

it('says in plain words when Telegram refuses the media, without the bot token', function (int $status, string $description, string $expected) {
    [$connector, $ctx] = telegramTarget($this);
    $bodies = [];

    fakeTelegramMedia(['sendPhoto' => [['status' => $status, 'body' => ['ok' => false, 'error_code' => $status, 'description' => $description]]]], $bodies);

    try {
        $this->runPlan($connector, new PublishRequest('pt_1', 'Hi', [$this->file('image/jpeg', size: 6 * 1024 * 1024)]), $ctx);
        $this->fail('No error.');
    } catch (PermanentError $e) {
        expect($e->reason)->toBe('media_rejected')
            ->and($e->getMessage())->toContain('Telegram did not accept the media')->toContain($expected)
            ->and($e->getMessage())->not->toContain(TG_TOKEN);
    }

    // Refused is refused: it is not sent a second time another way.
    expect($bodies)->toHaveCount(1);
})->with([
    'bad dimensions' => [400, 'Bad Request: PHOTO_INVALID_DIMENSIONS', 'PHOTO_INVALID_DIMENSIONS'],
    'too large' => [413, 'Request Entity Too Large', 'too large'],
]);

it('treats an answer without a message as unknown rather than sending again', function () {
    [$connector, $ctx] = telegramTarget($this);
    $bodies = [];
    fakeTelegramMedia(['sendPhoto' => true], $bodies);

    expect(fn () => $this->runPlan($connector, new PublishRequest('pt_1', 'Hi', [$this->file('image/jpeg', size: 10)]), $ctx))->toThrow(TransientError::class)
        ->and($bodies)->toHaveCount(1)
        // The Bot API cannot list a chat's messages: the engine is told nobody can tell.
        ->and($connector->reconcile(new Step('send_media', false), new PublishRequest('pt_1', 'Hi'), $ctx, new Checkpoint))->toBeNull();
});

it('deletes every message of a post', function () {
    [$connector, $ctx] = telegramTarget($this);
    $bodies = [];
    fakeTelegramMedia(['deleteMessage' => true, 'deleteMessages' => true], $bodies);

    $connector->delete('-1001234567890:55', $ctx);
    $connector->delete('-1001234567890:70,71,72', $ctx);

    expect($bodies[0])->toMatchArray(['method' => 'deleteMessage', 'json' => ['chat_id' => '-1001234567890', 'message_id' => 55]])
        ->and($bodies[1])->toMatchArray(['method' => 'deleteMessages', 'json' => ['chat_id' => '-1001234567890', 'message_ids' => [70, 71, 72]]]);
});
