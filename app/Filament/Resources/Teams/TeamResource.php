<?php

namespace App\Filament\Resources\Teams;

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use App\Enums\TeamRole;
use App\Filament\Resources\Teams\Pages\ListTeams;
use App\Filament\Resources\Teams\Pages\ViewTeam;
use App\Filament\Resources\WorkspaceUsage\WorkspaceUsageResource;
use App\Filament\Support\AuthorizesAsSuperadmin;
use App\Models\Plan;
use App\Models\Team;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * Workspaces. In code a workspace is a "team" (starter kit name).
 */
class TeamResource extends Resource
{
    use AuthorizesAsSuperadmin;

    protected static ?string $model = Team::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'Customers';

    protected static ?int $navigationSort = 20;

    protected static ?string $slug = 'workspaces';

    protected static ?string $modelLabel = 'workspace';

    protected static ?string $pluralModelLabel = 'workspaces';

    protected static ?string $recordTitleAttribute = 'name';

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Workspace')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('slug')->copyable(),
                        TextEntry::make('id')->label('Workspace ID'),
                        IconEntry::make('is_personal')->label('Personal workspace')->boolean(),
                        TextEntry::make('created_at')->label('Created')->dateTime(),
                        TextEntry::make('deleted_at')
                            ->label('Deleted')
                            ->dateTime()
                            ->visible(fn (Team $record): bool => $record->deleted_at !== null),
                    ]),
                Section::make('Plan')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('plan_name')
                            ->label('Current plan')
                            ->state(fn (Team $record): ?string => self::entitlements($record)->plan()?->name)
                            ->placeholder('No plan')
                            ->badge(),
                        TextEntry::make('subscription.status')
                            ->label('Subscription status')
                            ->formatStateUsing(fn (mixed $state): string => $state instanceof BackedEnum ? ucfirst(str_replace('_', ' ', (string) $state->value)) : (string) $state)
                            ->placeholder('No subscription'),
                        TextEntry::make('subscription.gateway')
                            ->label('Gateway')
                            ->placeholder('None'),
                        TextEntry::make('subscription.current_period_start')
                            ->label('Since')
                            ->dateTime()
                            ->placeholder('Unknown'),
                        TextEntry::make('subscription.trial_ends_at')
                            ->label('Trial ends')
                            ->dateTime()
                            ->placeholder('No trial'),
                    ]),
                Section::make('Usage and limits')
                    ->description(fn (?Team $record): string => 'What the workspace uses of what it may use right now: its plan, with any overrides applied. Posts and API calls are counted per calendar month in the workspace\'s timezone and start again on '.WorkspaceUsageResource::resetsOn($record).'.')
                    ->columns(3)
                    ->schema([
                        ...array_map(
                            fn (Limit $limit): TextEntry => TextEntry::make('limit_'.$limit->apiName())
                                ->label(ucfirst($limit->label()))
                                ->state(fn (Team $record): string => WorkspaceUsageResource::describe($record, $limit))
                                ->helperText(fn (Team $record): ?string => WorkspaceUsageResource::share($record, $limit))
                                ->color(fn (Team $record): ?string => WorkspaceUsageResource::color($record, $limit)),
                            Limit::cases(),
                        ),
                        ...array_map(
                            fn (Feature $feature): IconEntry => IconEntry::make('feature_'.$feature->apiName())
                                ->label($feature->label())
                                ->state(fn (Team $record): bool => self::entitlements($record)->allows($feature))
                                ->boolean(),
                            Feature::cases(),
                        ),
                    ]),
                Section::make('Limit overrides')
                    ->description('Set by an admin for this workspace only. They win over the plan until they expire.')
                    ->schema([
                        TextEntry::make('overrides')
                            ->hiddenLabel()
                            ->state(fn (Team $record): array => self::describeOverrides($record))
                            ->listWithLineBreaks()
                            ->placeholder('No overrides.'),
                    ]),
                Section::make('Members')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('memberships')
                            ->hiddenLabel()
                            ->table([
                                TableColumn::make('Name'),
                                TableColumn::make('Email'),
                                TableColumn::make('Role'),
                                TableColumn::make('Joined'),
                            ])
                            ->schema([
                                TextEntry::make('user.name')->placeholder('Deleted user'),
                                TextEntry::make('user.email')->copyable(),
                                TextEntry::make('role')
                                    ->formatStateUsing(fn (mixed $state): string => $state instanceof TeamRole ? $state->label() : (string) $state)
                                    ->badge()
                                    ->color('gray'),
                                TextEntry::make('created_at')->date(),
                            ])
                            ->placeholder('No members.'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['subscription.plan']))
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->description(fn (Team $record): string => $record->slug),
                TextColumn::make('owner')
                    ->label('Owner')
                    ->state(fn (Team $record): ?string => $record->owner()?->getAttribute('email'))
                    ->placeholder('No owner'),
                TextColumn::make('subscription.plan.name')
                    ->label('Plan')
                    ->badge()
                    ->placeholder('No plan'),
                TextColumn::make('memberships_count')
                    ->label('Members')
                    ->counts('memberships')
                    ->sortable(),
                IconColumn::make('has_overrides')
                    ->label('Overrides')
                    ->state(fn (Team $record): bool => filled($record->limit_overrides))
                    ->boolean(),
                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('plan')
                    ->options(fn (): array => Plan::query()->orderBy('sort')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['value'] ?? null),
                        fn (Builder $query): Builder => $query->whereHas(
                            'subscription',
                            fn (Builder $query): Builder => $query->where('plan_id', $data['value']),
                        ),
                    )),
                TrashedFilter::make(),
            ])
            ->recordActions([
                ViewAction::make(),
                ActionGroup::make(TeamActions::all()),
            ]);
    }

    /**
     * Read-only here: workspaces are created, renamed and deleted by their
     * owners in the app. Plan and overrides are changed through TeamActions.
     */
    protected static function abilities(?Model $record): array
    {
        return ['viewAny', 'view'];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTeams::route('/'),
            'view' => ViewTeam::route('/{record}'),
        ];
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    private static function entitlements(Team $team): TeamEntitlements
    {
        return app(Entitlements::class)->for($team);
    }

    /**
     * @return list<string>
     */
    private static function describeOverrides(Team $team): array
    {
        $lines = [];

        foreach ($team->limit_overrides ?? [] as $key => $override) {
            if (! is_array($override) || ! array_key_exists('value', $override)) {
                continue;
            }

            $value = match (true) {
                $override['value'] === null => 'unlimited',
                is_bool($override['value']) => $override['value'] ? 'on' : 'off',
                default => (string) json_encode($override['value']),
            };

            $expires = is_string($override['expires_at'] ?? null)
                ? Carbon::parse($override['expires_at'])
                : null;

            $lines[] = sprintf(
                '%s: %s%s',
                self::keyLabel((string) $key),
                $value,
                match (true) {
                    $expires === null => '',
                    $expires->isPast() => ' (expired '.$expires->toFormattedDateString().')',
                    default => ' (until '.$expires->toFormattedDateString().')',
                },
            );
        }

        return $lines;
    }

    public static function keyLabel(string $key): string
    {
        return ucfirst(Limit::tryFrom($key)?->label() ?? Feature::tryFrom($key)?->label() ?? $key);
    }
}
