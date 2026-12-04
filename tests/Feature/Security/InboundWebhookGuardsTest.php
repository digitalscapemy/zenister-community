<?php

use App\Http\Middleware\VerifySendscapeSignature;
use Illuminate\Support\Facades\Route;

/*
| What every incoming webhook route must have before its controller runs.
*/

it('rate limits every incoming webhook route', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'webhooks/'));

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        $throttles = array_filter($route->gatherMiddleware(), fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'throttle:'));

        expect($throttles)->not->toBeEmpty("{$route->uri()} has no rate limit.");
    }
});

it('refuses a Sendscape event without a valid signature, and all of them when no secret is saved', function () {
    config(['services.sendscape.webhook_secret' => 'whsec_test']);

    $body = json_encode(['id' => 'evt_1', 'type' => 'email.bounced', 'data' => ['to' => ['a@example.org'], 'bounce' => ['type' => 'Permanent']]]);
    $send = fn (array $headers) => $this->call('POST', '/webhooks/sendscape', [], [], [], $this->transformHeadersToServerVars($headers), $body);

    $now = (string) time();

    $send(['Sendscape-Timestamp' => $now, 'Sendscape-Signature' => 'v1='.hash_hmac('sha256', "{$now}.{$body}", 'wrong')])->assertStatus(401);

    // A captured request is no use five minutes later.
    $old = (string) (time() - VerifySendscapeSignature::TOLERANCE_SECONDS - 5);
    $send(['Sendscape-Timestamp' => $old, 'Sendscape-Signature' => VerifySendscapeSignature::sign($body, $old, 'whsec_test')])->assertStatus(401);

    $send(['Sendscape-Timestamp' => $now, 'Sendscape-Signature' => VerifySendscapeSignature::sign($body, $now, 'whsec_test')])->assertOk();

    config(['services.sendscape.webhook_secret' => '']);

    $send(['Sendscape-Timestamp' => $now, 'Sendscape-Signature' => VerifySendscapeSignature::sign($body, $now, '')])->assertStatus(503);
});
