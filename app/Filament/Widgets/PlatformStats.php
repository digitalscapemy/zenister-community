<?php

namespace App\Filament\Widgets;

use App\Connectors\ConnectorApps;
use App\Connectors\ConnectorCatalog;
use App\Enums\UserStatus;
use App\Models\EmailSuppression;
use App\Models\Team;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class PlatformStats extends StatsOverviewWidget
{
    protected ?string $heading = 'Platform';

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $apps = app(ConnectorApps::class);
        $platforms = app(ConnectorCatalog::class)->platforms();

        $enabled = count(array_filter($platforms, fn (string $platform): bool => $apps->isEnabled($platform)));

        return [
            Stat::make('Users', User::query()->count())
                ->description(User::query()->where('status', UserStatus::Suspended->value)->count().' suspended'),
            Stat::make('Workspaces', Team::query()->count()),
            Stat::make('Connectors enabled', $enabled.' of '.count($platforms)),
            Stat::make('Suppressed addresses', EmailSuppression::query()->active()->count()),
        ];
    }
}
