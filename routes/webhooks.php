<?php

use App\Http\Controllers\Billing\GatewayWebhookController;
use App\Http\Controllers\Webhooks\MetaWebhookController;
use App\Http\Controllers\Webhooks\SendscapeWebhookController;
use App\Http\Controllers\Webhooks\TelegramWebhookController;
use App\Http\Middleware\VerifySendscapeSignature;
use Illuminate\Support\Facades\Route;

/*
| Incoming webhooks from outside services. These routes are loaded without the
| "web" middleware group: no session, no CSRF. Each one verifies its own signature.
*/

Route::post('/webhooks/sendscape', SendscapeWebhookController::class)
    ->middleware(['throttle:600,1', VerifySendscapeSignature::class])
    ->name('webhooks.sendscape');

// Payment gateways: /webhooks/stripe and /webhooks/chip. Each gateway class
// verifies its own signature (App\Billing\Gateways) before anything is read.
Route::post('/webhooks/{gateway}', GatewayWebhookController::class)
    ->whereIn('gateway', ['stripe', 'chip'])
    ->middleware('throttle:1200,1')
    ->name('webhooks.billing');

// Updates from the shared Telegram bot, addressed per developer app. The
// controller compares Telegram's secret token header.
Route::post('/webhooks/platform/telegram/{app}', TelegramWebhookController::class)
    ->middleware('throttle:600,1')
    ->name('webhooks.telegram');

// Inbox events from Meta (comments, messages), addressed per developer app.
// GET is the subscription handshake (verify token), POST an event signed
// with the app secret. The controller checks both; a job reads the payload.
foreach (['facebook', 'instagram'] as $platform) {
    Route::get("/webhooks/platform/{$platform}/{app}", [MetaWebhookController::class, 'verify'])
        ->middleware('throttle:60,1');
    Route::post("/webhooks/platform/{$platform}/{app}", [MetaWebhookController::class, 'receive'])
        ->middleware('throttle:1200,1')
        ->name("webhooks.{$platform}");
}
