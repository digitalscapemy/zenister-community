<?php

namespace App\Providers;

use App\Mail\Transport\SendscapeTransport;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class MailServiceProvider extends ServiceProvider
{
    /**
     * Register the `sendscape` mail transport.
     */
    public function boot(): void
    {
        Mail::extend('sendscape', function (array $config = []): SendscapeTransport {
            $key = $config['key'] ?? config('services.sendscape.key');

            if (! is_string($key) || $key === '') {
                throw new InvalidArgumentException('The Sendscape API key is not set (SENDSCAPE_API_KEY).');
            }

            $baseUrl = $config['base_url'] ?? config('services.sendscape.base_url');
            $timeout = $config['timeout'] ?? config('services.sendscape.timeout');

            return new SendscapeTransport(
                $this->app->make(HttpFactory::class),
                $key,
                is_string($baseUrl) && $baseUrl !== '' ? $baseUrl : 'https://api.sendscape.ai/v1',
                is_numeric($timeout) ? (int) $timeout : 15,
            );
        });
    }
}
