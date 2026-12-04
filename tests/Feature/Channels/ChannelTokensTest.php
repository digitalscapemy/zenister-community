<?php

use App\Actions\Engine\RefreshChannelToken;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\TokenSet;
use App\Enums\ChannelStatus;
use App\Jobs\CheckChannelHealthJob;
use App\Jobs\RefreshChannelTokenJob;
use App\Models\Channel;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Tests\Feature\Channels\ConnectsChannels;

uses(ConnectsChannels::class);

beforeEach(function () {
    // Times are compared to the second below.
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->enableConnector('x', ['client_id' => 'x-id', 'client_secret' => 'x-secret-0123456789']);
});

function xChannel($test, ?CarbonImmutable $expiresAt = null, array $attributes = [], ?CarbonImmutable $refreshAt = null): Channel
{
    $expiresAt ??= CarbonImmutable::now()->addHours(2);

    return $test->channelWithTokens($test->team, 'x', new TokenSet(
        accessToken: 'x-access-old',
        refreshToken: 'x-refresh-old',
        expiresAt: $expiresAt,
        refreshable: true,
        refreshAt: $refreshAt,
    ), ['external_id' => fake()->unique()->numerify('##########'), ...$attributes]);
}

it('plans the refresh a margin before the token expires', function () {
    $channel = xChannel($this, CarbonImmutable::now()->addHours(2));

    expect($channel->credential->next_refresh_at->getTimestamp())
        ->toBe(now()->addHours(2)->subSeconds(900)->getTimestamp());
});

it('queues a refresh only for tokens that are due on live channels', function () {
    Queue::fake();

    $due = xChannel($this, CarbonImmutable::now()->addMinutes(5));
    $paused = xChannel($this, CarbonImmutable::now()->addMinutes(5), ['status' => ChannelStatus::Paused]);
    xChannel($this, CarbonImmutable::now()->addHours(2));                                                     // not due
    xChannel($this, CarbonImmutable::now()->addMinutes(5), ['status' => ChannelStatus::ReconnectRequired]);   // waits for the person
    xChannel($this, CarbonImmutable::now()->addMinutes(5), ['status' => ChannelStatus::Disconnected, 'disconnected_at' => now()]);

    $this->artisan('channels:refresh-tokens')->assertSuccessful();

    Queue::assertPushed(RefreshChannelTokenJob::class, 2);
    Queue::assertPushed(RefreshChannelTokenJob::class, fn (RefreshChannelTokenJob $job) => $job->channelId === $due->id);
    Queue::assertPushed(RefreshChannelTokenJob::class, fn (RefreshChannelTokenJob $job) => $job->channelId === $paused->id);
});

it('marks a channel whose token ran out and cannot renew itself', function () {
    Queue::fake();

    $expired = $this->channelWithTokens($this->team, 'x', new TokenSet('a', expiresAt: CarbonImmutable::now()->subHour()));
    $valid = $this->channelWithTokens($this->team, 'x', new TokenSet('a', expiresAt: CarbonImmutable::now()->addDays(20)));
    $forever = $this->channelWithTokens($this->team, 'x', new TokenSet('a'));

    $this->artisan('channels:refresh-tokens')->assertSuccessful();

    expect($expired->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($expired->fresh()->status_reason)->toBe('token_expired')
        ->and($valid->fresh()->status)->toBe(ChannelStatus::Active)
        ->and($forever->fresh()->status)->toBe(ChannelStatus::Active);

    // Nothing to refresh. (The owner is told about the reconnect, which may queue a mail.)
    Queue::assertNotPushed(RefreshChannelTokenJob::class);
});

it('refreshes through the queued job and keeps the new single-use refresh token', function () {
    $channel = xChannel($this, CarbonImmutable::now()->addMinutes(5));

    Http::fake(['https://api.x.com/2/oauth2/token' => Http::response(['access_token' => 'x-access-new', 'refresh_token' => 'x-refresh-new', 'expires_in' => 7200])]);

    $this->artisan('channels:refresh-tokens')->assertSuccessful(); // sync queue: the job runs now

    $credential = $channel->credential()->first();

    expect($credential->access_token)->toBe('x-access-new')
        ->and($credential->refresh_token)->toBe('x-refresh-new')
        ->and($credential->version)->toBe(2)
        ->and($this->rawCredential($channel, 'refresh_token'))->not->toContain('x-refresh-new');

    Http::assertSent(fn (Request $request) => $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'x-refresh-old');
    Http::assertSentCount(1);
});

it('does not refresh twice when another worker already did', function () {
    $channel = xChannel($this, CarbonImmutable::now()->addMinutes(5));
    $stale = Channel::query()->find($channel->id);

    Http::fake(['https://api.x.com/2/oauth2/token' => Http::response(['access_token' => 'x-access-new', 'refresh_token' => 'x-refresh-new', 'expires_in' => 7200])]);

    expect(app(RefreshChannelToken::class)->handle($channel))->toBe(RefreshChannelToken::REFRESHED)
        ->and(app(RefreshChannelToken::class)->handle($stale))->toBe(RefreshChannelToken::SKIPPED);

    Http::assertSentCount(1);
});

it('turns the channel into "needs reconnect" when the refresh token is dead', function () {
    $channel = xChannel($this, CarbonImmutable::now()->addMinutes(5));

    Http::fake(['*' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Value passed for the token was invalid.'], 400)]);

    expect(app(RefreshChannelToken::class)->handle($channel))->toBe(RefreshChannelToken::RECONNECT_REQUIRED);

    $channel->refresh();

    // Held, not failed: the scheduler reads this and keeps posts waiting.
    expect($channel->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($channel->status_reason)->toBe('token_revoked')
        ->and($channel->holdsPublishing())->toBeTrue()
        ->and($channel->holdReason())->toBe('reconnect_required')
        ->and(Channel::query()->publishable()->count())->toBe(0)
        ->and(Channel::query()->connected()->count())->toBe(1);

    // It is not picked up again until the person reconnects.
    Queue::fake();
    $this->artisan('channels:refresh-tokens');
    Queue::assertNothingPushed();
});

it('keeps the channel active on temporary refresh failures and backs off', function (array $body, int $status) {
    $channel = xChannel($this, CarbonImmutable::now()->addMinutes(5));

    Http::fake(['*' => Http::response($body, $status)]);

    expect(app(RefreshChannelToken::class)->handle($channel))->toBe(RefreshChannelToken::RETRY_LATER);

    $credential = $channel->credential()->first();

    expect($channel->fresh()->status)->toBe(ChannelStatus::Active)
        ->and($credential->refresh_token)->toBe('x-refresh-old')
        ->and($credential->refresh_failures)->toBe(1)
        ->and($credential->next_refresh_at->isFuture())->toBeTrue();
})->with([
    'server error' => [['error' => 'server_error'], 503],
    'rate limited' => [[], 429],
    'an unclear 400' => [['error' => 'temporarily_unavailable'], 400],
    // Our app's secret is wrong: an admin's problem, not the channel's.
    'invalid client' => [['error' => 'invalid_client'], 401],
]);

it('refreshes an expired token before a channel is used', function () {
    $channel = xChannel($this, CarbonImmutable::now()->subMinute(), refreshAt: CarbonImmutable::now()->addHour());

    Http::fake(['https://api.x.com/2/oauth2/token' => Http::response(['access_token' => 'x-access-new', 'refresh_token' => 'x-refresh-new', 'expires_in' => 7200])]);

    $context = app(RefreshChannelToken::class)->freshContext($channel);

    expect($context->tokens->accessToken)->toBe('x-access-new')
        ->and($context->app->get('client_id'))->toBe('x-id');
});

it('does not hand out a context with an expired token', function () {
    $channel = xChannel($this, CarbonImmutable::now()->subMinute());

    Http::fake(['*' => Http::response('', 503)]);

    expect(fn () => app(RefreshChannelToken::class)->freshContext($channel))->toThrow(TransientError::class);
    expect($channel->fresh()->status)->toBe(ChannelStatus::Active);

    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['error' => 'invalid_grant'], 400)]);
    $channel->credential()->update(['next_refresh_at' => now()->subMinute()]);

    expect(fn () => app(RefreshChannelToken::class)->freshContext($channel->fresh()))->toThrow(AuthExpired::class);
    expect($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired);
});

it('queues a daily health check for channels that were not checked lately', function () {
    Queue::fake();

    $never = Channel::factory()->create(['team_id' => $this->team->id]);
    $old = Channel::factory()->create(['team_id' => $this->team->id, 'last_health_check_at' => now()->subDays(2)]);
    Channel::factory()->create(['team_id' => $this->team->id, 'last_health_check_at' => now()->subHour()]);
    Channel::factory()->needsReconnect()->create(['team_id' => $this->team->id]);
    Channel::factory()->disconnected()->create(['team_id' => $this->team->id]);

    $this->artisan('channels:check-health')->assertSuccessful();

    Queue::assertPushed(CheckChannelHealthJob::class, 2);
    Queue::assertPushed(CheckChannelHealthJob::class, fn (CheckChannelHealthJob $job) => in_array($job->channelId, [$never->id, $old->id], true));
});

it('schedules the token sweep and the health sweep', function () {
    $commands = collect(Schedule::events())->map(fn ($event) => $event->command ?? '')->implode(' | ');

    expect($commands)->toContain('channels:refresh-tokens')->toContain('channels:check-health');
});

it('says which statuses hold publishing', function () {
    expect(ChannelStatus::Active->holdsPublishing())->toBeFalse()
        ->and(ChannelStatus::ReconnectRequired->holdsPublishing())->toBeTrue()
        ->and(ChannelStatus::Paused->holdsPublishing())->toBeTrue()
        ->and(ChannelStatus::Disconnected->holdsPublishing())->toBeFalse();
});
