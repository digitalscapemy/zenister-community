<?php

namespace App\Filament\Resources\WorkspaceUsage;

use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Entitlements\UsageMeter;
use App\Filament\Resources\Teams\TeamResource;
use App\Filament\Resources\WorkspaceUsage\Pages\ListWorkspaceUsage;
use App\Filament\Support\AuthorizesAsSuperadmin;
use App\Models\Plan;
use App\Models\Team;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Usage per workspace: every counter against the limit that applies to the
 * workspace right now (its plan, with any override). Read-only; limits are
 * changed on the workspace itself (Workspaces, "Override limits").
 *
 * The counters are read per row, so the table stays paginated.
 */
class WorkspaceUsageResource extends Resource
{
    use AuthorizesAsSuperadmin;

    /** From this share of a limit on, a counter is marked as close to it. */
    public const NEAR = 0.8;

    protected static ?string $model = Team::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Customers';

    protected static ?int $navigationSort = 25;

    protected static ?string $navigationLabel = 'Usage';

    protected static ?string $slug = 'usage';

    protected static ?string $modelLabel = 'workspace usage';

    protected static ?string $pluralModelLabel = 'usage';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(25)
            ->paginationPageOptions([10, 25, 50])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['subscription.plan']))
            ->columns([
                TextColumn::make('name')
                    ->label('Workspace')
                    ->searchable()
                    ->sortable()
                    ->description(fn (Team $record): string => $record->slug),
                TextColumn::make('plan')
                    ->state(fn (Team $record): ?string => app(Entitlements::class)->for($record)->plan()?->name)
                    ->badge()
                    ->placeholder('No plan'),
                ...array_map(
                    fn (Limit $limit): TextColumn => TextColumn::make('usage_'.$limit->apiName())
                        ->label(ucfirst($limit->label()))
                        ->state(fn (Team $record): string => self::describe($record, $limit))
                        ->description(fn (Team $record): ?string => self::share($record, $limit))
                        ->color(fn (Team $record): ?string => self::color($record, $limit))
                        ->alignEnd(),
                    array_values(array_filter(Limit::cases(), fn (Limit $limit): bool => $limit->tracksUsage())),
                ),
                TextColumn::make('created_at')
                    ->label('Created')
                    ->date()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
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
            ])
            ->recordActions([
                Action::make('workspace')
                    ->label('Workspace')
                    ->icon(Heroicon::OutlinedBuildingOffice2)
                    ->url(fn (Team $record): string => TeamResource::getUrl('view', ['record' => $record])),
            ]);
    }

    /**
     * "3 of 10", "1.25 of 20 GB", "12 of unlimited". A limit nothing is
     * counted against is only what is allowed: "365", "Unlimited".
     */
    public static function describe(Team $team, Limit $limit): string
    {
        $entitlements = app(Entitlements::class)->for($team);

        if (! $limit->tracksUsage()) {
            $allowed = $entitlements->limit($limit);

            return $allowed === null ? 'Unlimited' : number_format($allowed);
        }
        $divisor = $limit->unitMultiplier();
        $unit = $limit === Limit::MediaStorage ? ' GB' : '';

        $used = $entitlements->used($limit);
        $allowed = $entitlements->limit($limit);

        return sprintf(
            '%s of %s',
            $divisor > 1 ? (string) round($used / $divisor, 2) : number_format($used),
            $allowed === null ? 'unlimited' : number_format(intdiv($allowed, $divisor)).$unit,
        );
    }

    /**
     * How full the limit is, in words: "30%", "Limit reached", "Not in plan".
     * Null for an unlimited limit.
     */
    public static function share(Team $team, Limit $limit): ?string
    {
        $ratio = self::ratio($team, $limit);

        return match (true) {
            ! $limit->tracksUsage() => null,
            $ratio === null => app(Entitlements::class)->for($team)->limit($limit) === null ? null : 'Not in plan',
            $ratio >= 1.0 => 'Limit reached',
            default => round($ratio * 100).'%',
        };
    }

    /**
     * The Filament colour of a counter: red at the limit, amber close to it.
     */
    public static function color(Team $team, Limit $limit): ?string
    {
        $ratio = self::ratio($team, $limit);

        return match (true) {
            ! $limit->tracksUsage() => null,
            $ratio === null => 'gray',
            $ratio >= 1.0 => 'danger',
            $ratio >= self::NEAR => 'warning',
            default => null,
        };
    }

    /**
     * The day the monthly counters (posts, API calls) start again: in the
     * workspace's timezone when one is given, else the application's.
     */
    public static function resetsOn(?Team $team = null): string
    {
        return app(UsageMeter::class)->periodEnd(team: $team)->format('j F Y');
    }

    /**
     * Used as a share of allowed. Null when there is no limit, or the
     * plan does not include the thing at all (limit 0).
     */
    private static function ratio(Team $team, Limit $limit): ?float
    {
        $entitlements = app(Entitlements::class)->for($team);
        $allowed = $entitlements->limit($limit);

        if ($allowed === null || $allowed === 0 || ! $limit->tracksUsage()) {
            return null;
        }

        return $entitlements->used($limit) / $allowed;
    }

    /**
     * Read-only: counters are counted, not typed in.
     */
    protected static function abilities(?Model $record): array
    {
        return ['viewAny'];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWorkspaceUsage::route('/'),
        ];
    }
}
