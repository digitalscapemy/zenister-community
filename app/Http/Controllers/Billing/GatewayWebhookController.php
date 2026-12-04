<?php

namespace App\Http\Controllers\Billing;

use App\Billing\Exceptions\InvalidWebhook;
use App\Billing\GatewayEvents;
use App\Billing\GatewayRegistry;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * `POST /webhooks/stripe` and `POST /webhooks/chip`: what a payment gateway
 * tells us. The gateway class checks the signature; nothing is read from a
 * request that fails it.
 */
class GatewayWebhookController extends Controller
{
    public function __invoke(Request $request, string $gateway, GatewayRegistry $gateways, GatewayEvents $events): Response
    {
        abort_unless($gateways->has($gateway), 404);

        try {
            $event = $gateways->get($gateway)->parseWebhook($request);
        } catch (InvalidWebhook $e) {
            abort($e->status, $e->getMessage());
        }

        try {
            $events->receive($event);
        } catch (Throwable $e) {
            report($e);

            // Not a 2xx: the gateway sends the event again later.
            return response('The event could not be processed. Send it again.', 500);
        }

        return response('OK', 200);
    }
}
