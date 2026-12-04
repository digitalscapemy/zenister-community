<?php

namespace App\Filament\Resources\WorkspaceUsage\Pages;

use App\Filament\Resources\WorkspaceUsage\WorkspaceUsageResource;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListWorkspaceUsage extends ListRecords
{
    protected static string $resource = WorkspaceUsageResource::class;

    protected static ?string $title = 'Usage';

    public function getSubheading(): string|Htmlable|null
    {
        return 'What every workspace uses of what its plan allows, overrides included. Posts and API calls are counted per calendar month and start again on '.WorkspaceUsageResource::resetsOn().', at midnight in each workspace\'s own timezone.';
    }
}
