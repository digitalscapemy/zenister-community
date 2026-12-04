<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\FlowsServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\MailServiceProvider;
use App\Providers\McpServiceProvider;
use App\Providers\MediaServiceProvider;
use App\Providers\PostsServiceProvider;
use App\Providers\SettingsServiceProvider;
use App\Support\Cloud;
use Sentry\Laravel\ServiceProvider;

return [
    AppServiceProvider::class,
    SettingsServiceProvider::class,
    // After the settings: it reads the DSN that /admin wrote into config (not auto-discovered).
    ServiceProvider::class,
    AdminPanelProvider::class,
    FortifyServiceProvider::class,
    MailServiceProvider::class,
    McpServiceProvider::class,
    MediaServiceProvider::class,
    PostsServiceProvider::class,
    FlowsServiceProvider::class,
    // The hosted edition, when its private cloud/ folder is installed (App\Support\Cloud).
    ...(class_exists(Cloud::PROVIDER) ? [Cloud::PROVIDER] : []),
];
