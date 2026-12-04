<?php

namespace App\Filament\Resources\Plans;

use App\Enums\PlanStatus;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Plans\Pages\CreatePlan;
use App\Filament\Resources\Plans\Pages\EditPlan;
use App\Filament\Resources\Plans\Pages\ListPlans;
use App\Filament\Support\AuthorizesAsSuperadmin;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Support\Cloud;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use UnitEnum;

class PlanResource extends Resource
{
    use AuthorizesAsSuperadmin;

    // Billing is off on a self-hosted copy.
    protected static function inEdition(): bool
    {
        return Cloud::billingEnabled();
    }

    protected static ?string $model = Plan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Plan')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('key')
                            ->required()
                            ->maxLength(64)
                            ->regex('/^[a-z0-9][a-z0-9_-]*$/')
                            ->unique(ignoreRecord: true)
                            ->disabledOn('edit')
                            ->helperText('Lowercase letters, numbers, dashes and underscores. Cannot be changed later.'),
                        Textarea::make('description')
                            ->rows(2)
                            ->maxLength(1000)
                            ->columnSpanFull(),
                        Select::make('status')
                            ->options(self::statusOptions())
                            ->default(PlanStatus::Active->value)
                            ->required()
                            ->selectablePlaceholder(false)
                            ->native(false)
                            ->helperText('Legacy and archived plans stay on existing workspaces but cannot be chosen.'),
                        TextInput::make('trial_days')
                            ->label('Trial days')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(365)
                            ->default(0)
                            ->required(),
                        TextInput::make('tier')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->required()
                            ->helperText('Higher is a bigger plan. Decides what counts as an upgrade.'),
                        TextInput::make('sort')
                            ->label('Display order')
                            ->numeric()
                            ->integer()
                            ->default(0)
                            ->required(),
                        Toggle::make('is_public')
                            ->label('Public')
                            ->helperText('Shown on the pricing page and in the plan picker.'),
                        Toggle::make('is_default')
                            ->label('Default plan')
                            ->helperText('New workspaces start on this plan. Turning it on moves the flag from the current default.')
                            // The default can only be moved, never left empty.
                            ->disabled(fn (?Plan $record): bool => $record instanceof Plan && $record->is_default),
                    ]),
                Section::make('Limits')
                    ->description('How much a workspace on this plan may use. Leave a limit blank for unlimited; 0 turns it off.')
                    ->columns(3)
                    ->schema(PlanEntitlementsForm::limitFields()),
                Section::make('Features')
                    ->description('What a workspace on this plan may open.')
                    ->columns(4)
                    ->schema(PlanEntitlementsForm::featureFields()),
                Section::make('Connectors')
                    ->description('Which platforms a workspace on this plan may connect. A connector must also be enabled under Connectors.')
                    ->schema(PlanEntitlementsForm::connectorFields()),
                Section::make('Prices')
                    ->description('One active price per currency and billing interval. To change what a plan costs, archive the price and add a new one: workspaces already subscribed keep paying the old one.')
                    ->schema([
                        Repeater::make('prices')
                            ->relationship()
                            ->hiddenLabel()
                            ->addActionLabel('Add price')
                            ->defaultItems(0)
                            ->reorderable(false)
                            ->columns(4)
                            ->schema([
                                Select::make('currency')
                                    ->options(['MYR' => 'MYR', 'USD' => 'USD'])
                                    ->required()
                                    ->native(false),
                                Select::make('interval')
                                    ->options(['month' => 'Monthly', 'year' => 'Yearly'])
                                    ->required()
                                    ->native(false),
                                TextInput::make('amount_minor')
                                    ->label('Amount (sen / cents)')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(0)
                                    ->required()
                                    ->helperText('4900 = 49.00'),
                                Select::make('status')
                                    ->options(['active' => 'Active', 'archived' => 'Archived'])
                                    ->default('active')
                                    ->required()
                                    ->native(false),
                                Toggle::make('tax_inclusive')
                                    ->label('Amount includes SST')
                                    ->helperText('Off: SST is added on top for customers it applies to.')
                                    ->columnSpan(2),
                                TextInput::make('stripe_price_id')
                                    ->label('Stripe price ID')
                                    ->maxLength(255)
                                    ->placeholder('Made automatically')
                                    ->helperText('Only to use a price that already exists in Stripe (price_...).')
                                    ->columnSpan(2),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('sort')
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->description(fn (Plan $record): string => $record->key),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (PlanStatus $state): string => ucfirst($state->value))
                    ->color(fn (PlanStatus $state): string => match ($state) {
                        PlanStatus::Active => 'success',
                        PlanStatus::Legacy => 'warning',
                        PlanStatus::Archived => 'gray',
                    }),
                IconColumn::make('is_public')
                    ->label('Public')
                    ->boolean(),
                IconColumn::make('is_default')
                    ->label('Default')
                    ->boolean(),
                TextColumn::make('workspaces_count')
                    ->label('Workspaces')
                    ->counts(['subscriptions as workspaces_count' => fn (Builder $query) => $query->whereNotIn(
                        'status',
                        array_column(SubscriptionStatus::ended(), 'value'),
                    )])
                    ->sortable(),
                TextColumn::make('trial_days')
                    ->label('Trial days'),
                TextColumn::make('sort')
                    ->label('Order')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(self::statusOptions()),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    /**
     * A plan with subscriptions, or the default plan, is archived instead of deleted.
     */
    protected static function abilities(?Model $record): array
    {
        $deletable = $record instanceof Plan
            && ! $record->is_default
            && $record->subscriptions()->doesntExist();

        return ['viewAny', 'view', 'create', 'update', ...($deletable ? ['delete'] : [])];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPlans::route('/'),
            'create' => CreatePlan::route('/create'),
            'edit' => EditPlan::route('/{record}/edit'),
        ];
    }

    /**
     * A plan as the audit log records it: its own fields, entitlements and prices.
     *
     * @return array<string, mixed>
     */
    public static function auditSnapshot(Plan $plan): array
    {
        return [
            ...Arr::only($plan->attributesToArray(), ['key', 'name', 'description', 'tier', 'status', 'is_public', 'is_default', 'trial_days', 'sort', 'entitlements']),
            'prices' => $plan->prices()
                ->orderBy('currency')
                ->orderBy('interval')
                ->get()
                ->map(fn (PlanPrice $price): string => "{$price->currency} {$price->amount_minor} / {$price->interval} ({$price->status})")
                ->all(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function statusOptions(): array
    {
        return collect(PlanStatus::cases())
            ->mapWithKeys(fn (PlanStatus $status): array => [$status->value => ucfirst($status->value)])
            ->all();
    }
}
