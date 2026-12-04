<?php

namespace App\Providers\Filament;

use App\Http\Controllers\Admin\RedirectToLoginController;
use App\Http\Middleware\AuthenticateAdmin;
use App\Http\Middleware\EnsureSessionIsCurrent;
use App\Http\Middleware\LeaveInertiaForAdmin;
use Filament\Actions\Action;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The superadmin panel at /admin.
 *
 * It signs people in with the app's own login (web guard): there is no
 * separate admin login page. Who gets in is decided by User::canAccessPanel():
 * superadmins with two-factor authentication on (App\Support\AdminTwoFactor).
 */
class AdminPanelProvider extends PanelProvider
{
    public const PRIMARY_COLOR = '#ff7a45';

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->authGuard('web')
            // Not a login page: sends signed-out visitors to the app's login.
            ->login(RedirectToLoginController::class)
            ->brandName('Zenister Admin')
            ->darkMode(true, isForced: true)
            ->colors([
                'primary' => Color::hex(self::PRIMARY_COLOR),
            ])
            ->navigationGroups([
                NavigationGroup::make('Customers'),
                NavigationGroup::make('Content'),
                NavigationGroup::make('Billing'),
                NavigationGroup::make('Connectors'),
                NavigationGroup::make('System'),
            ])
            ->userMenuItems([
                Action::make('backToApp')
                    ->label('Back to Zenister')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->url(fn (): string => url('/')),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                EnsureSessionIsCurrent::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                LeaveInertiaForAdmin::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                AuthenticateAdmin::class,
            ]);
    }
}
