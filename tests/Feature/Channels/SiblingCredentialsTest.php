<?php

use App\Actions\Channels\DisconnectChannel;
use App\Actions\Engine\RefreshChannelToken;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\TokenSet;
use App\Enums\ChannelStatus;
use App\Jobs\RefreshChannelTokenJob;
use App\Models\AuditLog;
use App\Models\Channel;
use App\Models\ChannelCredential;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Channels\ConnectsChannels;

uses(ConnectsChannels::class);

/*
| Sibling channels: several accounts connected from ONE sign-in that all
| hold the same tokens (Tumblr blogs, LinkedIn Pages, Google locations).
| Tumblr replaces the refresh token on every refresh, so a refresh has to
| reach every copy at once, and one sibling must be able to leave or come
| back without breaking the others.
*/

const TUMBLR_TOKEN_URL = 'https://api.tumblr.com/v2/oauth2/token';

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->enableConnector('tumblr', ['consumer_key' => 'tu-key', 'consumer_secret' => 'tu-secret-0123']);
    $this->planFor($this->team, ['channels.max' => 10]);
    $this->actingAs($this->user);
    Http::preventStrayRequests();

    // Answers of an earlier `Http::fake` stay first in line: start over for each new set.
    $this->fake = function (array $answers) {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake($answers);
    };

    $this->blog = fn (string $name) => ['name' => $name, 'title' => ucfirst($name), 'uuid' => "t:{$name}", 'url' => "https://{$name}.tumblr.com/", 'admin' => true];

    // A Tumblr sign-in that answers with these tokens and blogs.
    $this->signIn = function (string $access, string $refresh, array $blogs) {
        ($this->fake)([
            TUMBLR_TOKEN_URL => Http::response(['access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => 2520, 'scope' => 'basic write offline_access']),
            'https://api.tumblr.com/v2/user/info' => Http::response(['response' => ['user' => ['name' => 'ada', 'blogs' => array_map($this->blog, $blogs)]]]),
        ]);
    };

    // Run the sign-in up to the callback.
    $this->callback = function (?string $reconnect = null) {
        $location = $this->post('/app/channels/connect/tumblr', array_filter(['channel' => $reconnect]))->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $this->get("/connect/tumblr/callback?code=tu-code&state={$query['state']}");
    };

    // Sign in and connect the chosen blogs on the "Choose accounts" screen.
    $this->connect = function (array $blogs, array $choose, string $access = 'tu-access-1', string $refresh = 'tu-refresh-1') {
        ($this->signIn)($access, $refresh, $blogs);

        $id = basename((string) parse_url(($this->callback)()->headers->get('Location'), PHP_URL_PATH));

        // A sign-in with a single blog connects it right away; several are chosen from.
        if (count($blogs) > 1) {
            $this->post("/app/channels/choose/{$id}", ['accounts' => array_map(fn (string $name) => "t:{$name}", $choose)])->assertSessionHasNoErrors();
        }

        return array_map(fn (string $name) => Channel::query()->where('external_id', "t:{$name}")->connected()->sole(), $choose);
    };

    $this->credential = fn (Channel $channel) => ChannelCredential::query()->find($channel->id);

    $this->refreshAnswers = fn (string $access, string $refresh) => ($this->fake)([
        TUMBLR_TOKEN_URL => Http::response(['access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => 2520]),
    ]);

    // Make every stored token due for a refresh.
    $this->expire = fn () => ChannelCredential::query()->update(['expires_at' => now()->subMinute(), 'next_refresh_at' => now()->subMinute()]);
});

it('knows the channels of one sign-in as siblings, by a fingerprint that is not the token', function () {
    [$a, $b] = ($this->connect)(['one', 'two', 'three'], ['one', 'two']);

    $key = ($this->credential)($a)->grant_key;

    expect($key)->toBeString()->toHaveLength(64)
        ->and(($this->credential)($b)->grant_key)->toBe($key)
        ->and($key)->not->toContain('tu-refresh-1')
        ->and($key)->not->toBe(hash('sha256', 'tu-refresh-1'))
        ->and(app(ChannelContexts::class)->siblings(($this->credential)($a))->pluck('channel_id')->all())->toBe([$b->id]);

    // A second sign-in is another grant: its channel is nobody's sibling.
    [$c] = ($this->connect)(['one', 'two', 'three'], ['three'], 'tu-access-2', 'tu-refresh-2');

    expect(($this->credential)($c)->grant_key)->not->toBe($key)
        ->and(app(ChannelContexts::class)->siblings(($this->credential)($c)))->toHaveCount(0)
        ->and(app(ChannelContexts::class)->siblings(($this->credential)($a)))->toHaveCount(1);
});

it('gives every sibling the new tokens when one of them is refreshed', function () {
    [$a, $b] = ($this->connect)(['one', 'two'], ['one', 'two']);
    $other = $this->channelWithTokens($this->team, 'tumblr', new TokenSet('tu-other', 'tu-other-refresh', CarbonImmutable::now()->addMinutes(40), refreshable: true), ['external_id' => 't:other']);

    ($this->expire)();
    ($this->refreshAnswers)('tu-access-2', 'tu-refresh-2');

    expect(app(RefreshChannelToken::class)->handle($a))->toBe(RefreshChannelToken::REFRESHED);

    foreach ([$a, $b] as $channel) {
        $credential = ($this->credential)($channel);

        // The refresh token Tumblr just replaced is in neither row.
        expect($credential->access_token)->toBe('tu-access-2')
            ->and($credential->refresh_token)->toBe('tu-refresh-2')
            ->and($credential->expires_at->getTimestamp())->toBe(now()->addSeconds(2520)->getTimestamp())
            ->and($credential->next_refresh_at->isFuture())->toBeTrue()
            ->and($credential->version)->toBe(2)
            ->and($credential->refresh_failures)->toBe(0);
    }

    expect(($this->credential)($a)->grant_key)->toBe(($this->credential)($b)->grant_key)
        // A channel with other tokens is left alone.
        ->and(($this->credential)($other)->refresh_token)->toBe('tu-other-refresh')
        ->and(($this->credential)($other)->version)->toBe(1);

    // The sibling's own turn finds nothing to do: the old refresh token is never sent twice.
    expect(app(RefreshChannelToken::class)->handle($b))->toBe(RefreshChannelToken::SKIPPED);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'tu-refresh-1');
});

it('refreshes the shared tokens once when the sweep finds every sibling due', function () {
    [$a, $b, $c] = ($this->connect)(['one', 'two', 'three'], ['one', 'two', 'three']);

    ($this->expire)();
    ($this->refreshAnswers)('tu-access-2', 'tu-refresh-2');

    // The sync queue runs the three jobs one after the other.
    $this->artisan('channels:refresh-tokens')->assertSuccessful();

    Http::assertSentCount(1);

    expect(collect([$a, $b, $c])->map(fn (Channel $channel) => ($this->credential)($channel)->refresh_token)->unique()->all())->toBe(['tu-refresh-2']);
});

it('uses the tokens a sibling refreshed when the other is used next', function () {
    [$a, $b] = ($this->connect)(['one', 'two'], ['one', 'two']);

    ($this->expire)();
    ($this->refreshAnswers)('tu-access-2', 'tu-refresh-2');

    app(RefreshChannelToken::class)->freshContext($a);

    expect(app(RefreshChannelToken::class)->freshContext($b->fresh())->tokens->accessToken)->toBe('tu-access-2');

    Http::assertSentCount(1);
});

it('asks every sibling for a reconnect when the shared refresh token is dead', function () {
    [$a, $b] = ($this->connect)(['one', 'two'], ['one', 'two']);
    $other = $this->channelWithTokens($this->team, 'tumblr', new TokenSet('tu-other', 'tu-other-refresh', CarbonImmutable::now()->addMinutes(40), refreshable: true), ['external_id' => 't:other']);

    ($this->expire)();
    ($this->fake)([TUMBLR_TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400)]);

    expect(app(RefreshChannelToken::class)->handle($a))->toBe(RefreshChannelToken::RECONNECT_REQUIRED)
        ->and($a->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($b->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($b->fresh()->status_reason)->toBe('token_revoked')
        ->and(($this->credential)($b)->next_refresh_at)->toBeNull()
        ->and($other->fresh()->status)->toBe(ChannelStatus::Active)
        ->and(AuditLog::query()->where('action', 'channel.reconnect_required')->count())->toBe(2);

    // Neither is tried again until a person reconnects.
    Queue::fake();
    $this->artisan('channels:refresh-tokens');
    Queue::assertPushed(RefreshChannelTokenJob::class, 1);
    Queue::assertPushed(RefreshChannelTokenJob::class, fn (RefreshChannelTokenJob $job) => $job->channelId === $other->id);
});

it('backs every sibling off after a temporary failure and keeps them active', function () {
    [$a, $b] = ($this->connect)(['one', 'two'], ['one', 'two']);

    ($this->expire)();
    ($this->fake)([TUMBLR_TOKEN_URL => Http::response('', 503)]);

    expect(app(RefreshChannelToken::class)->handle($a))->toBe(RefreshChannelToken::RETRY_LATER)
        ->and($b->fresh()->status)->toBe(ChannelStatus::Active)
        ->and(($this->credential)($b)->refresh_failures)->toBe(1)
        ->and(($this->credential)($b)->next_refresh_at->getTimestamp())->toBe(now()->addSeconds(120)->getTimestamp())
        // The tokens themselves are untouched.
        ->and(($this->credential)($b)->refresh_token)->toBe('tu-refresh-1');

    // The sweep does not hit Tumblr once per sibling.
    Queue::fake();
    $this->artisan('channels:refresh-tokens');
    Queue::assertNothingPushed();
});

it('carries the siblings along when one of them is reconnected', function () {
    [$a, $b, $gone] = ($this->connect)(['one', 'two', 'gone'], ['one', 'two', 'gone']);
    [$separate] = ($this->connect)(['three'], ['three'], 'tu-separate', 'tu-separate-refresh');

    // The shared grant died: all three wait for a reconnect.
    Channel::query()->whereKey([$a->id, $b->id, $gone->id])->update(['status' => ChannelStatus::ReconnectRequired, 'status_reason' => 'token_revoked']);

    // The person reconnects blog "one". Tumblr no longer lists "gone", and also reaches "three".
    ($this->signIn)('tu-access-9', 'tu-refresh-9', ['one', 'two', 'three']);

    ($this->callback)($a->id)
        ->assertRedirect('/app/channels')
        ->assertSessionHas('channelNotice.type', 'success');

    expect(Channel::query()->connected()->count())->toBe(4)
        ->and($a->fresh()->status)->toBe(ChannelStatus::Active)
        ->and(($this->credential)($a)->refresh_token)->toBe('tu-refresh-9')
        // The sibling got the new tokens as well and works again.
        ->and($b->fresh()->status)->toBe(ChannelStatus::Active)
        ->and($b->fresh()->status_reason)->toBeNull()
        ->and(($this->credential)($b)->access_token)->toBe('tu-access-9')
        ->and(($this->credential)($b)->refresh_token)->toBe('tu-refresh-9')
        ->and(($this->credential)($b)->grant_key)->toBe(($this->credential)($a)->grant_key)
        ->and(AuditLog::query()->where('action', 'channel.reconnected')->where('subject_id', $b->id)->exists())->toBeTrue()
        // A sibling the sign-in did not return keeps waiting, with what it had.
        ->and($gone->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and(($this->credential)($gone)->refresh_token)->toBe('tu-refresh-1')
        // A channel from another sign-in is not taken over, although this sign-in reaches its blog.
        ->and(($this->credential)($separate)->refresh_token)->toBe('tu-separate-refresh')
        ->and(AuditLog::query()->where('action', 'channel.reconnected')->where('subject_id', $separate->id)->exists())->toBeFalse();
});

it('leaves a paused sibling paused when it takes the new tokens', function () {
    [$a, $b] = ($this->connect)(['one', 'two'], ['one', 'two']);

    $b->forceFill(['status' => ChannelStatus::Paused])->save();

    ($this->signIn)('tu-access-9', 'tu-refresh-9', ['one', 'two']);
    ($this->callback)($a->id);

    expect($b->fresh()->status)->toBe(ChannelStatus::Paused)
        ->and(($this->credential)($b)->refresh_token)->toBe('tu-refresh-9');
});

it('carries the siblings along when one is chosen again on the "Choose accounts" screen', function () {
    [$a, $b] = ($this->connect)(['one', 'two'], ['one', 'two']);

    ($this->connect)(['one', 'two'], ['one'], 'tu-access-9', 'tu-refresh-9');

    expect(Channel::query()->connected()->count())->toBe(2)
        ->and(($this->credential)($a)->refresh_token)->toBe('tu-refresh-9')
        ->and(($this->credential)($b)->refresh_token)->toBe('tu-refresh-9');
});

it('keeps the other siblings working when one is disconnected', function () {
    $this->enableConnector('x', ['client_id' => 'x-id', 'client_secret' => 'x-secret-0123456789']);

    // X revokes a token when asked. Two channels that hold the same one stand in for siblings here.
    $tokens = new TokenSet('x-access', 'x-refresh', CarbonImmutable::now()->addHour(), refreshable: true);
    $a = $this->channelWithTokens($this->team, 'x', $tokens, ['external_id' => '1001']);
    $b = $this->channelWithTokens($this->team, 'x', $tokens, ['external_id' => '1002']);

    ($this->fake)(['https://api.x.com/2/oauth2/revoke' => Http::response(['revoked' => true])]);

    app(DisconnectChannel::class)->handle($a);

    expect($a->fresh()->status)->toBe(ChannelStatus::Disconnected)
        ->and(($this->credential)($a))->toBeNull()
        // The sibling still has its copy, and X was not told to forget it.
        ->and($b->fresh()->status)->toBe(ChannelStatus::Active)
        ->and(($this->credential)($b)->refresh_token)->toBe('x-refresh');

    Http::assertNothingSent();

    // The last channel that holds the tokens takes them along.
    app(DisconnectChannel::class)->handle($b->fresh());

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.x.com/2/oauth2/revoke' && $request['token'] === 'x-refresh');
});

it('refreshes the remaining siblings after one was disconnected', function () {
    [$a, $b, $c] = ($this->connect)(['one', 'two', 'three'], ['one', 'two', 'three']);

    app(DisconnectChannel::class)->handle($a);

    ($this->expire)();
    ($this->refreshAnswers)('tu-access-2', 'tu-refresh-2');

    expect(app(RefreshChannelToken::class)->handle($c))->toBe(RefreshChannelToken::REFRESHED)
        ->and(($this->credential)($b)->refresh_token)->toBe('tu-refresh-2')
        ->and(($this->credential)($c)->refresh_token)->toBe('tu-refresh-2')
        ->and(($this->credential)($a))->toBeNull();
});

it('does not make siblings of channels whose tokens differ or are missing', function () {
    $this->enableConnector('telegram', ['bot_token' => '123456:telegram-bot-token', 'bot_username' => 'zenister_bot']);

    $one = $this->channelWithTokens($this->team, 'tumblr', new TokenSet('same-access', 'refresh-A', refreshable: true), ['external_id' => 't:a']);
    $two = $this->channelWithTokens($this->team, 'tumblr', new TokenSet('same-access', 'refresh-B', refreshable: true), ['external_id' => 't:b']);
    $chatA = $this->channelWithTokens($this->team, 'telegram', new TokenSet, ['external_id' => '-1001']);
    $chatB = $this->channelWithTokens($this->team, 'telegram', new TokenSet, ['external_id' => '-1002']);

    expect(($this->credential)($one)->grant_key)->not->toBe(($this->credential)($two)->grant_key)
        ->and(($this->credential)($chatA)->grant_key)->toBeNull()
        ->and(app(ChannelContexts::class)->siblings(($this->credential)($chatA)))->toHaveCount(0)
        ->and(app(ChannelContexts::class)->lockGroup($chatB->id)->pluck('channel_id')->all())->toBe([$chatB->id]);
});
