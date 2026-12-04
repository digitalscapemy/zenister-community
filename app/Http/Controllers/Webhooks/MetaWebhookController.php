<?php

namespace App\Http\Controllers\Webhooks;

use App\Connectors\OAuth\MetaWebhooks;
use App\Connectors\Runtime\ChannelContexts;
use App\Http\Controllers\Controller;
use App\Jobs\Inbox\IngestInboxWebhookJob;
use App\Models\ConnectorApp;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Webhooks from Meta for the inbox: /webhooks/platform/{facebook|instagram}/{app}.
 *
 * GET is the subscription handshake: Meta sends the verify token typed in
 * the developer console (`webhook_verify_token`) and a challenge to echo.
 * POST is an event: its `X-Hub-Signature-256` must be the HMAC of the raw
 * body with the app's `app_secret`. Anything else is refused.
 *
 * The request only verifies and queues; a job reads the payload. Meta
 * expects an answer within a few seconds and sends the event again
 * otherwise, which is harmless: messages are stored once.
 */
class MetaWebhookController extends Controller
{
    public function verify(Request $request, string $app, ChannelContexts $contexts): Response
    {
        $challenge = MetaWebhooks::challenge($request, $contexts->app($this->platform($request), $this->app($request, $app)));

        abort_if($challenge === null, 403);

        return response($challenge, 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request, string $app, ChannelContexts $contexts): Response
    {
        $platform = $this->platform($request);

        abort_unless(MetaWebhooks::signed($request, $contexts->app($platform, $this->app($request, $app))), 403);

        $payload = json_decode($request->getContent(), true);

        if (is_array($payload) && $payload !== []) {
            IngestInboxWebhookJob::dispatch($platform, $payload);
        }

        return response('EVENT_RECEIVED', 200, ['Content-Type' => 'text/plain']);
    }

    private function platform(Request $request): string
    {
        // /webhooks/platform/{platform}/{app}: each platform has its own route, so the segment is one of the two.
        $platform = (string) $request->segment(3);

        abort_unless(in_array($platform, ['facebook', 'instagram'], true), 404);

        return $platform;
    }

    /**
     * The developer app the address names. The secret that signs the event
     * is this app's, so an unknown ID can verify nothing.
     */
    private function app(Request $request, string $app): ConnectorApp
    {
        $connectorApp = preg_match('/^[0-9a-f-]{36}$/i', $app) === 1
            ? ConnectorApp::query()->where('platform', $this->platform($request))->whereNull('instance_host')->find($app)
            : null;

        abort_if($connectorApp === null, 404);

        return $connectorApp;
    }
}
