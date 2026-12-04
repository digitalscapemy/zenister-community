<?php

use App\Actions\Webhooks\RotateWebhookSecret;
use App\Enums\TeamRole;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Notifications\Webhooks\WebhookEndpointFailingNotification;
use App\Support\SafeHttp;
use App\Webhooks\DeliveryPolicy;
use App\Webhooks\WebhookSender;
use App\Webhooks\WebhookSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Tests\Feature\Webhooks\Outbound\SendsWebhooks;

uses(SendsWebhooks::class);

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->setUpWebhooks($this->team);
    Queue::fake([DeliverWebhookJob::class]);
    Notification::fake();
    $this->hook = $this->endpoint($this->team, ['*'], ['url' => 'https://hooks.example.org/zenister?source=zen']);
    $this->sender = app(WebhookSender::class);
});

afterEach(fn () => SafeHttp::resolveUsing(null));

/**
 * Fail a delivery until it has used every attempt, moving the clock to
 * each retry. Returns the waits, in seconds, between the attempts.
 *
 * @return list<int>
 */
function exhaust($test, WebhookDelivery $delivery): array
{
    $waits = [];

    for ($attempt = 1; $attempt <= DeliveryPolicy::maxAttempts(); $attempt++) {
        $delivery = $test->sender->attempt($delivery->id);

        if ($delivery->next_attempt_at !== null) {
            $waits[] = (int) now()->diffInSeconds($delivery->next_attempt_at);
            $test->travelTo($delivery->next_attempt_at);
        }
    }

    return $waits;
}

/*
| One attempt
*/
it('posts the exact stored body, signed, to the endpoint', function () {
    Http::fake(['hooks.example.org/*' => Http::response('ok', 200)]);

    $delivery = $this->delivery($this->hook);
    $result = $this->sender->attempt($delivery->id);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($delivery) {
        $timestamp = (int) $request->header('webhook-timestamp')[0];

        return $request->method() === 'POST'
            && $request->url() === 'https://hooks.example.org/zenister?source=zen'
            && $request->body() === $delivery->payload
            && $request->header('Content-Type')[0] === 'application/json'
            && $request->header('User-Agent')[0] === 'Zenister-Webhooks/1'
            && $request->header('webhook-id')[0] === $delivery->event_id
            && $timestamp === now()->getTimestamp()
            && $request->header('webhook-signature')[0] === WebhookSignature::sign($this->hook->secret, $delivery->event_id, $timestamp, $delivery->payload);
    });

    expect($result->status)->toBe(WebhookDeliveryStatus::Succeeded)
        ->and($result->attempts)->toBe(1)
        ->and($result->response_status)->toBe(200)
        ->and($result->response_excerpt)->toBe('ok')
        ->and($result->error)->toBeNull()
        ->and($result->next_attempt_at)->toBeNull()
        ->and($result->completed_at)->not->toBeNull()
        ->and($this->hook->fresh()->last_success_at)->not->toBeNull();
});

it('never follows a redirect: it is an answer that is not 2xx', function () {
    Http::fake(['hooks.example.org/*' => Http::response('', 302, ['Location' => 'https://elsewhere.example.org/'])]);

    $result = $this->sender->attempt($this->delivery($this->hook)->id);

    Http::assertSentCount(1);

    expect($result->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($result->response_status)->toBe(302)
        ->and(config('webhooks.timeout'))->toBe(10);
});

it('sends a delivery once, even when two workers pick it up', function () {
    Http::fake(['*' => Http::response('', 200)]);

    $delivery = $this->delivery($this->hook);

    expect($this->sender->attempt($delivery->id))->not->toBeNull()
        ->and($this->sender->attempt($delivery->id))->toBeNull();

    Http::assertSentCount(1);
});

it('does nothing for a delivery that is not due yet or is already held by a worker', function () {
    Http::fake();

    $later = $this->delivery($this->hook);
    $later->forceFill(['next_attempt_at' => now()->addMinute()])->save();

    $held = $this->delivery($this->hook);
    $held->forceFill(['lease_expires_at' => now()->addSeconds(30)])->save();

    expect($this->sender->attempt($later->id))->toBeNull()->and($this->sender->attempt($held->id))->toBeNull();

    Http::assertNothingSent();
});

it('signs with both secrets for 24 hours after a rotation', function () {
    Http::fake(['*' => Http::response('', 200)]);

    $old = $this->hook->secret;
    $hook = app(RotateWebhookSecret::class)->handle($this->user, $this->hook);

    expect($hook->secret)->not->toBe($old)->and($hook->signingSecrets())->toBe([$hook->secret, $old]);

    $delivery = $this->delivery($hook);
    $this->sender->attempt($delivery->id);

    $header = Http::recorded()[0][0]->header('webhook-signature')[0];
    $timestamp = now()->getTimestamp();

    expect(explode(' ', $header))->toHaveCount(2)
        ->and(WebhookSignature::verify($hook->secret, $delivery->event_id, $timestamp, $delivery->payload, $header))->toBeTrue()
        ->and(WebhookSignature::verify($old, $delivery->event_id, $timestamp, $delivery->payload, $header))->toBeTrue();

    $this->travel(25)->hours();

    expect($hook->fresh()->signingSecrets())->toBe([$hook->secret]);
});

it('keeps only the first kilobyte of the answer', function () {
    Http::fake(['*' => Http::response(str_repeat('é', 2000), 500)]);

    $result = $this->sender->attempt($this->delivery($this->hook)->id);

    expect(strlen($result->response_excerpt))->toBe(1024)
        ->and(mb_check_encoding($result->response_excerpt, 'UTF-8'))->toBeTrue();
});

/*
| Retries
*/
it('retries a failed delivery after 30 seconds and counts the failure', function () {
    Http::fake(['*' => Http::response('upstream unavailable', 503)]);

    $result = $this->sender->attempt($this->delivery($this->hook)->id);

    expect($result->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($result->attempts)->toBe(1)
        ->and($result->response_status)->toBe(503)
        ->and($result->response_excerpt)->toBe('upstream unavailable')
        ->and($result->next_attempt_at->equalTo(now()->addSeconds(30)))->toBeTrue()
        ->and($result->lease_expires_at)->toBeNull();

    Queue::assertPushed(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) => $job->deliveryId === $result->id && $job->delay->equalTo(now()->addSeconds(30)));

    $hook = $this->hook->fresh();

    expect($hook->consecutive_failures)->toBe(1)
        ->and($hook->failing_since->equalTo(now()))->toBeTrue()
        ->and($hook->last_failure_at)->not->toBeNull()
        ->and($hook->status)->toBe(WebhookEndpointStatus::Enabled);
});

it('follows the retry schedule for eight attempts, then gives up', function () {
    Http::fake(['*' => Http::response('', 500)]);

    $delivery = $this->delivery($this->hook);
    $waits = exhaust($this, $delivery);

    expect($waits)->toBe([30, 120, 600, 3600, 14400, 43200, 86400]);

    $delivery->refresh();

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Exhausted)
        ->and($delivery->attempts)->toBe(8)
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($this->hook->fresh()->consecutive_failures)->toBe(8);

    Http::assertSentCount(8);

    // Nothing more is tried by itself.
    $this->travel(3)->days();
    expect($this->sender->attempt($delivery->id))->toBeNull();
    Http::assertSentCount(8);
});

it('uses the same event id and body, and a fresh timestamp, on every attempt', function () {
    Http::fake(['*' => Http::response('', 500)]);

    $delivery = $this->delivery($this->hook);
    $this->sender->attempt($delivery->id);
    $this->travel(30)->seconds();
    $this->sender->attempt($delivery->id);

    [[$first], [$second]] = Http::recorded()->all();

    expect($first->header('webhook-id'))->toBe($second->header('webhook-id'))
        ->and($first->body())->toBe($second->body())
        ->and((int) $second->header('webhook-timestamp')[0] - (int) $first->header('webhook-timestamp')[0])->toBe(30)
        ->and($first->header('webhook-signature'))->not->toBe($second->header('webhook-signature'));
});

it('adds up to ten percent of jitter to a wait', function () {
    config(['webhooks.jitter' => 0.1]);

    $seconds = collect(range(1, 40))->map(fn () => (int) now()->diffInSeconds(DeliveryPolicy::nextAttemptAt(4)));

    expect($seconds->min())->toBeGreaterThanOrEqual(3600)
        ->and($seconds->max())->toBeLessThanOrEqual(3960)
        ->and($seconds->unique()->count())->toBeGreaterThan(1);
});

it('waits what Retry-After asks when that is longer, up to an hour', function (int $status, string $retryAfter, int $expected) {
    Http::fake(['*' => Http::response('', $status, ['Retry-After' => $retryAfter])]);

    $result = $this->sender->attempt($this->delivery($this->hook)->id);

    expect((int) now()->diffInSeconds($result->next_attempt_at))->toBe($expected);
})->with([
    '429, longer than the schedule' => [429, '300', 300],
    '503, longer than the schedule' => [503, '120', 120],
    'shorter than the schedule' => [429, '5', 30],
    'never more than an hour' => [429, '86400', 3600],
    'only for 429 and 503' => [500, '300', 30],
]);

it('treats a timeout or a refused connection as a failure and says which', function (string $message, string $error) {
    Http::fake(['*' => fn () => throw new ConnectionException($message)]);

    $result = $this->sender->attempt($this->delivery($this->hook)->id);

    expect($result->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($result->error)->toBe($error)
        ->and($result->response_status)->toBeNull()
        ->and($result->attempts)->toBe(1);
})->with([
    'timeout' => ['cURL error 28: Operation timed out after 10001 milliseconds', 'timeout'],
    'refused' => ['cURL error 7: Failed to connect to hooks.example.org port 443', 'connection_failed'],
    'tls' => ['cURL error 60: SSL certificate problem: self-signed certificate', 'tls_error'],
]);

it('ends a run of failures with any success', function () {
    Http::fakeSequence()->push('', 500)->push('', 200);

    $this->sender->attempt($this->delivery($this->hook)->id);
    $this->hook->forceFill(['warned_at' => now()])->save();

    $this->sender->attempt($this->delivery($this->hook)->id);

    $hook = $this->hook->fresh();

    expect($hook->consecutive_failures)->toBe(0)
        ->and($hook->failing_since)->toBeNull()
        ->and($hook->warned_at)->toBeNull();
});

it('queues retries whose job was lost, from the row', function () {
    Http::fake(['*' => Http::response('', 500)]);

    $lost = $this->sender->attempt($this->delivery($this->hook)->id);
    $fresh = $this->delivery($this->hook);
    $fresh->forceFill(['next_attempt_at' => now()->addHour()])->save();

    Queue::fake([DeliverWebhookJob::class]);
    $this->travelTo($lost->next_attempt_at->addMinutes(2));

    $this->artisan('webhooks:work')->assertSuccessful();

    Queue::assertPushed(DeliverWebhookJob::class, 1);
    Queue::assertPushed(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) => $job->deliveryId === $lost->id);

    $event = collect(Schedule::events())->first(fn ($event) => str_contains((string) $event->command, 'webhooks:work'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('* * * * *');
});

it('deletes deliveries after thirty days', function () {
    Http::fake(['*' => Http::response('', 200)]);

    $old = $this->sender->attempt($this->delivery($this->hook)->id);
    $this->travel(31)->days();
    $recent = $this->sender->attempt($this->delivery($this->hook)->id);

    $this->artisan('webhooks:work')->assertSuccessful();

    expect(WebhookDelivery::query()->pluck('id')->all())->toBe([$recent->id])
        ->and(WebhookDelivery::query()->find($old->id))->toBeNull();
});

/*
| Switching an endpoint off
*/
it('switches the endpoint off at once on 410 Gone', function () {
    Http::fake(['*' => Http::response('', 410)]);
    $admin = $this->member($this->team, TeamRole::Admin);
    $editor = $this->member($this->team, TeamRole::Editor);

    $result = $this->sender->attempt($this->delivery($this->hook)->id);
    $hook = $this->hook->fresh();

    expect($result->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($result->next_attempt_at)->toBeNull()
        ->and($hook->status)->toBe(WebhookEndpointStatus::Disabled)
        ->and($hook->disabled_reason)->toBe('gone')
        ->and(auditEntry('webhook.disabled')->changes['reason'])->toBe('gone');

    Notification::assertSentTo([$this->user, $admin], WebhookEndpointFailingNotification::class, fn ($notification) => $notification->disabled);
    Notification::assertNotSentTo($editor, WebhookEndpointFailingNotification::class);
    Queue::assertNotPushed(DeliverWebhookJob::class);
});

it('fails what is still waiting for an endpoint that was paused or disabled, without sending', function () {
    Http::fake();

    $delivery = $this->delivery($this->hook);
    $this->hook->forceFill(['status' => WebhookEndpointStatus::Paused])->save();

    $result = $this->sender->attempt($delivery->id);

    expect($result->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($result->error)->toBe('endpoint_paused')
        ->and($result->attempts)->toBe(0);

    Http::assertNothingSent();
});

it('does not switch an endpoint off before five days, however many events ran out', function () {
    Http::fake(['*' => Http::response('', 500)]);
    config(['webhooks.backoff' => [1, 1, 1, 1, 1, 1, 1]]);

    for ($i = 0; $i < 12; $i++) {
        exhaust($this, $this->delivery($this->hook));
    }

    expect($this->hook->fresh()->status)->toBe(WebhookEndpointStatus::Enabled)
        ->and(WebhookDelivery::query()->where('status', 'exhausted')->count())->toBe(12);
});

it('does not switch an endpoint off after five days with fewer than ten events out of attempts', function () {
    Http::fake(['*' => Http::response('', 500)]);
    config(['webhooks.backoff' => [1, 1, 1, 1, 1, 1, 1]]);

    for ($i = 0; $i < 9; $i++) {
        exhaust($this, $this->delivery($this->hook));
    }

    $this->travel(6)->days();
    $this->artisan('webhooks:work')->assertSuccessful();

    expect($this->hook->fresh()->status)->toBe(WebhookEndpointStatus::Enabled);
});

it('switches an endpoint off after five days without a success and ten events out of attempts', function () {
    Http::fake(['*' => Http::response('', 500)]);
    config(['webhooks.backoff' => [1, 1, 1, 1, 1, 1, 1]]);

    for ($i = 0; $i < 9; $i++) {
        exhaust($this, $this->delivery($this->hook));
    }

    $this->travel(5)->days();

    // The tenth runs out after the fifth day: that is the moment.
    exhaust($this, $this->delivery($this->hook));

    $hook = $this->hook->fresh();

    expect($hook->status)->toBe(WebhookEndpointStatus::Disabled)
        ->and($hook->disabled_reason)->toBe('consecutive_failures')
        ->and(auditEntry('webhook.disabled')->changes['reason'])->toBe('consecutive_failures');

    Notification::assertSentTo($this->user, WebhookEndpointFailingNotification::class, fn ($notification) => $notification->disabled);
});

it('is not switched off when something got through in those five days', function () {
    config(['webhooks.backoff' => [1, 1, 1, 1, 1, 1, 1]]);
    $up = false;
    Http::fake(['*' => function () use (&$up) {
        return Http::response('', $up ? 200 : 500);
    }]);

    for ($i = 0; $i < 10; $i++) {
        exhaust($this, $this->delivery($this->hook));
    }

    $this->travel(4)->days();

    $up = true;
    $this->sender->attempt($this->delivery($this->hook)->id);
    $up = false;

    $this->travel(2)->days();
    $this->artisan('webhooks:work')->assertSuccessful();

    expect($this->hook->fresh()->status)->toBe(WebhookEndpointStatus::Enabled);
});

it('warns the owners once after two days of failures', function () {
    Http::fake(['*' => Http::response('', 500)]);

    $this->sender->attempt($this->delivery($this->hook)->id);

    $this->travel(1)->days();
    $this->artisan('webhooks:work')->assertSuccessful();
    Notification::assertNothingSent();

    $this->travel(1)->days();
    $this->artisan('webhooks:work')->assertSuccessful();
    $this->artisan('webhooks:work')->assertSuccessful();

    Notification::assertSentToTimes($this->user, WebhookEndpointFailingNotification::class, 1);
    Notification::assertSentTo($this->user, WebhookEndpointFailingNotification::class, fn ($notification) => ! $notification->disabled);

    expect($this->hook->fresh()->status)->toBe(WebhookEndpointStatus::Enabled);
});

/*
| SSRF
*/
it('never calls an address that resolves to a private network', function (string $ip) {
    Http::fake();
    $this->fakeDns(['hooks.example.org' => [$ip]]);

    $result = $this->sender->attempt($this->delivery($this->hook)->id);

    Http::assertNothingSent();

    expect($result->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($result->error)->toBe('blocked_address')
        ->and($result->response_status)->toBeNull()
        ->and($result->attempts)->toBe(1);
})->with([
    'loopback' => '127.0.0.1',
    'private network' => '10.0.0.5',
    'cloud metadata' => '169.254.169.254',
    'ipv6 loopback' => '::1',
]);

it('checks the address again on every attempt, so a DNS change after saving does not get through', function () {
    Http::fake(['*' => Http::response('', 500)]);

    $delivery = $this->delivery($this->hook);
    $this->sender->attempt($delivery->id);
    Http::assertSentCount(1);

    // The host now points inside.
    $this->fakeDns(['hooks.example.org' => ['192.168.1.10']]);
    $this->travel(30)->seconds();

    $result = $this->sender->attempt($delivery->id);

    Http::assertSentCount(1);
    expect($result->error)->toBe('blocked_address')->and($result->attempts)->toBe(2);
});

it('does not call an endpoint whose stored address is not plain public https', function (string $url) {
    Http::fake();

    $hook = WebhookEndpoint::factory()->create(['team_id' => $this->team->id, 'url' => $url]);
    $result = $this->sender->attempt($this->delivery($hook)->id);

    Http::assertNothingSent();
    expect($result->error)->toBe('blocked_address');
})->with([
    'http' => 'http://hooks.example.org/in',
    'ip literal' => 'https://10.0.0.5/in',
    'localhost' => 'https://localhost/in',
    'another port' => 'https://hooks.example.org:8443/in',
    'credentials' => 'https://user:pass@hooks.example.org/in',
]);

it('reports a host that does not resolve as a DNS error', function () {
    Http::fake();
    $this->fakeDns(['hooks.example.org' => []]);

    $result = $this->sender->attempt($this->delivery($this->hook)->id);

    Http::assertNothingSent();
    expect($result->error)->toBe('dns_error');
});
