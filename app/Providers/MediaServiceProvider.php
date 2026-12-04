<?php

namespace App\Providers;

use App\Media\MediaStorage;
use App\Settings\SystemSettings;
use Illuminate\Support\ServiceProvider;

/**
 * The media library's storage: the `media` disk, which is the local disk
 * until Cloudflare R2 is set up in .env or in /admin, Integrations.
 */
class MediaServiceProvider extends ServiceProvider
{
    /**
     * Register the media services.
     */
    public function register(): void
    {
        $this->app->singleton(MediaStorage::class);
    }

    /**
     * Point the disk at the right storage now, and again every time admin
     * settings are applied: after a save in /admin, and when another
     * process saved (SystemSettings::refreshIfStale()). The disk built from
     * the old settings is dropped, the way built mailers are.
     *
     * Registered after SettingsServiceProvider, so the settings saved in
     * /admin are already in config here.
     */
    public function boot(): void
    {
        $storage = $this->app->make(MediaStorage::class);

        $storage->configure();

        $this->app->make(SystemSettings::class)->afterApplying(fn () => $storage->configure());

        $this->loadRoutesFrom(base_path('routes/media.php'));
    }
}
