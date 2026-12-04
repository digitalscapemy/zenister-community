<?php

namespace App\Http\Controllers\Webhooks;

use App\Connectors\Telegram\TelegramUpdates;
use App\Http\Controllers\Controller;
use App\Jobs\Inbox\IngestInboxWebhookJob;
use App\Models\ConnectorApp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Updates from the shared Telegram bot: POST /webhooks/platform/telegram/{app}.
 *
 * Telegram signs nothing; it repeats the secret given to `setWebhook` in a
 * header, and that is compared in constant time. Without a saved secret the
 * endpoint refuses everything. One-time connect codes are read from the
 * updates here; messages written to the bot in a group go to the inbox.
 */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, string $app, TelegramUpdates $updates): JsonResponse
    {
        $connectorApp = preg_match('/^[0-9a-f-]{36}$/i', $app) === 1
            ? ConnectorApp::query()->where('platform', 'telegram')->find($app)
            : null;

        $secret = $connectorApp->credentials['webhook_secret'] ?? null;
        $given = $request->header('X-Telegram-Bot-Api-Secret-Token');

        if (! is_string($secret) || $secret === '' || ! is_string($given) || ! hash_equals($secret, $given)) {
            abort(403);
        }

        $update = (array) $request->json()->all();

        $updates->ingest($update);

        // The inbox reads what people write to the bot in a group. A job decides what is kept;
        // the update does not say which bot it was sent to, so the name travels with it.
        $botUsername = $connectorApp->credentials['bot_username'] ?? null;

        if (is_string($botUsername) && $botUsername !== '' && in_array($update['message']['chat']['type'] ?? null, ['group', 'supergroup'], true)) {
            IngestInboxWebhookJob::dispatch('telegram', ['message' => $update['message'], 'bot_username' => $botUsername]);
        }

        return response()->json(['ok' => true]);
    }
}
