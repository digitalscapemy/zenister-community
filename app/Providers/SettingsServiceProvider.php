<?php

namespace App\Providers;

use App\Connectors\ConnectorApps;
use App\Connectors\ConnectorCatalog;
use App\Settings\IntegrationCatalog;
use App\Settings\SystemSettings;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Laravel\Socialite\SocialiteManager;
use Sentry\SentrySdk;
use Sentry\State\HubInterface;

/**
 * Admin-managed configuration: system settings (integration keys) and
 * connector app credentials, both stored encrypted and edited from /admin.
 */
class SettingsServiceProvider extends ServiceProvider
{
    /**
     * Register the settings services.
     */
    public function register(): void
    {
        $this->app->singleton(IntegrationCatalog::class);
        $this->app->singleton(SystemSettings::class);
        $this->app->singleton(ConnectorCatalog::class);

        // Scoped: decrypted credentials are kept for one request or job only.
        $this->app->scoped(ConnectorApps::class);
    }

    /**
     * Write the values saved in /admin over their config keys, so they win
     * over .env everywhere `config()` is read, and keep them fresh for as
     * long as this process lives.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SystemSettings::class);

        $settings->afterApplying(function (): void {
            $this->syncSentry();
            $this->forgetServicesBuiltFromConfig();
        });
        $settings->apply();

        // A queue worker boots once and then runs jobs for hours. Check
        // before each job, and on each pass of the loop, whether an admin
        // has saved settings since (web requests: ApplySystemSettings).
        // Listened to directly rather than through Queue::before(), which
        // would build the queue manager on every web request.
        // The listener must return nothing: a worker that gets `false` back
        // from a Looping listener treats itself as paused and runs no jobs.
        Event::listen([JobProcessing::class, Looping::class], function (): void {
            $this->app->make(SystemSettings::class)->refreshIfStale();
        });
    }

    /**
     * Sentry reads `sentry.*`; /admin writes `services.sentry.*`. The DSN only
     * counts while Sentry is switched on there. A Sentry client already built
     * (a worker that has run for hours) is built again with the new values.
     */
    private function syncSentry(): void
    {
        $dsn = config('services.sentry.dsn');
        $on = (bool) config('services.sentry.enabled') && is_string($dsn) && $dsn !== '';

        config([
            'sentry.dsn' => $on ? $dsn : null,
            'sentry.environment' => config('services.sentry.environment') ?: null,
        ]);

        if ($this->app->resolved(HubInterface::class)) {
            $this->app->forgetInstance(HubInterface::class);
            SentrySdk::setCurrentHub($this->app->make(HubInterface::class));
        }
    }

    /**
     * Mailers and sign-in drivers copy their config when they are first
     * used. Drop the ones already built, so the next use reads the new
     * values (a Sendscape API key, a Google client secret).
     */
    private function forgetServicesBuiltFromConfig(): void
    {
        if ($this->app->resolved('mail.manager')) {
            $this->app->make('mail.manager')->forgetMailers();
            $this->app->forgetInstance('mailer');
        }

        if ($this->app->resolved(SocialiteFactory::class)) {
            $socialite = $this->app->make(SocialiteFactory::class);

            // The real manager only: a test double has no drivers to forget.
            if ($socialite::class === SocialiteManager::class) {
                $socialite->forgetDrivers();
            }
        }
    }
}
