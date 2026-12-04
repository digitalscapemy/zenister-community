<?php

namespace App\Console\Commands;

use App\Connectors\ConnectorApps;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Telegram\TelegramConnector;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('zenister:telegram-webhook')]
#[Description('Point the shared Telegram bot at this app\'s webhook (needs a public https APP_URL)')]
class TelegramSetWebhook extends Command
{
    /**
     * Without a webhook the bot is polled when someone verifies a connect
     * code, which is fine for development and small installs.
     */
    public function handle(ConnectorApps $apps, ChannelContexts $contexts, TelegramConnector $telegram): int
    {
        $app = $apps->activeApp('telegram');

        if ($app === null || blank($app->credentials['bot_token'] ?? null)) {
            $this->components->error('Save the Telegram bot token in /admin, Connectors first.');

            return self::FAILURE;
        }

        if (blank($app->credentials['webhook_secret'] ?? null)) {
            $this->components->error('Save a webhook secret token for Telegram in /admin, Connectors first.');

            return self::FAILURE;
        }

        $url = url("/webhooks/platform/telegram/{$app->id}");

        if (! str_starts_with($url, 'https://')) {
            $this->components->error("Telegram only calls https addresses, and APP_URL gives [{$url}].");

            return self::FAILURE;
        }

        try {
            $telegram->setWebhook($contexts->app('telegram'), $url);
        } catch (ConnectorException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Telegram now sends updates to {$url}.");

        return self::SUCCESS;
    }
}
