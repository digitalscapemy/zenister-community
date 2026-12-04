<?php

namespace App\Filament\Resources\Coupons;

use App\Audit\Audit;
use App\Filament\Resources\Coupons\Pages\ManageCoupons;
use App\Filament\Support\AuthorizesAsSuperadmin;
use App\Models\Coupon;
use App\Models\Plan;
use App\Support\Cloud;
use BackedEnum;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use UnitEnum;

/**
 * Discount codes. What a coupon takes off, and for how long, cannot be
 * changed once somebody used it: archive it and make a new one.
 */
class CouponResource extends Resource
{
    use AuthorizesAsSuperadmin;

    // Billing is off on a self-hosted copy.
    protected static function inEdition(): bool
    {
        return Cloud::billingEnabled();
    }

    protected static ?string $model = Coupon::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'code';

    public static function form(Schema $schema): Schema
    {
        $used = fn (?Coupon $record): bool => $record instanceof Coupon && $record->times_redeemed > 0;

        return $schema
            ->columns(2)
            ->components([
                TextInput::make('code')
                    ->required()
                    ->maxLength(64)
                    ->regex('/^[A-Za-z0-9][A-Za-z0-9_-]*$/')
                    // Codes are stored upper case, so "save" and "SAVE" are the same code.
                    ->rule(fn (?Coupon $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        $taken = Coupon::query()
                            ->where('code', Coupon::normalise((string) $value))
                            ->when($record !== null, fn ($query) => $query->whereKeyNot($record?->getKey()))
                            ->exists();

                        if ($taken) {
                            $fail('This code is already used by another coupon.');
                        }
                    })
                    ->dehydrateStateUsing(fn (?string $state): string => Coupon::normalise((string) $state))
                    ->disabledOn('edit')
                    ->helperText('What people type. Letters, numbers, dashes; upper and lower case are the same.'),
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->helperText('For your own reference, and shown on Stripe invoices.'),
                Select::make('kind')
                    ->label('Discount')
                    ->options(['percent' => 'Percentage', 'amount' => 'Fixed amount'])
                    ->default('percent')
                    ->required()
                    ->live()
                    ->native(false)
                    ->selectablePlaceholder(false)
                    ->disabled($used),
                TextInput::make('percent_off')
                    ->label('Percent off')
                    ->numeric()
                    ->minValue(0.01)
                    ->maxValue(100)
                    ->step(0.01)
                    ->suffix('%')
                    ->required(fn (Get $get): bool => $get('kind') !== 'amount')
                    ->visible(fn (Get $get): bool => $get('kind') !== 'amount')
                    ->disabled($used),
                TextInput::make('amount_off_minor')
                    ->label('Amount off (sen / cents)')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->required(fn (Get $get): bool => $get('kind') === 'amount')
                    ->visible(fn (Get $get): bool => $get('kind') === 'amount')
                    ->helperText('1000 = 10.00')
                    ->disabled($used),
                Select::make('currency')
                    ->options(self::currencies())
                    ->required(fn (Get $get): bool => $get('kind') === 'amount')
                    ->visible(fn (Get $get): bool => $get('kind') === 'amount')
                    ->native(false)
                    ->helperText('A fixed amount only works on prices in this currency.')
                    ->disabled($used),
                Select::make('duration')
                    ->options([
                        Coupon::ONCE => 'First invoice only',
                        Coupon::REPEATING => 'A number of months',
                        Coupon::FOREVER => 'Every invoice',
                    ])
                    ->default(Coupon::ONCE)
                    ->required()
                    ->live()
                    ->native(false)
                    ->selectablePlaceholder(false)
                    ->disabled($used),
                TextInput::make('duration_months')
                    ->label('Months')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(120)
                    ->required(fn (Get $get): bool => $get('duration') === Coupon::REPEATING)
                    ->visible(fn (Get $get): bool => $get('duration') === Coupon::REPEATING)
                    ->disabled($used),
                TextInput::make('max_redemptions')
                    ->label('Redemption limit')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->placeholder('Unlimited')
                    ->helperText('How many workspaces may use it. A workspace uses a coupon once.'),
                Select::make('plan_ids')
                    ->label('Plans')
                    ->options(fn (): array => Plan::query()->orderBy('sort')->orderBy('name')->pluck('name', 'id')->all())
                    ->multiple()
                    ->placeholder('Every plan')
                    ->native(false)
                    ->dehydrateStateUsing(fn (mixed $state): ?array => blank($state) ? null : array_values((array) $state)),
                DateTimePicker::make('starts_at')
                    ->label('Valid from')
                    ->native(false)
                    ->seconds(false),
                DateTimePicker::make('expires_at')
                    ->label('Valid until')
                    ->native(false)
                    ->seconds(false)
                    ->after('starts_at'),
                Select::make('status')
                    ->options(['active' => 'Active', 'archived' => 'Archived'])
                    ->default('active')
                    ->required()
                    ->native(false)
                    ->selectablePlaceholder(false)
                    ->helperText('An archived coupon cannot be entered any more. Subscriptions that have it keep it.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('code')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('code')
                    ->searchable()
                    ->copyable()
                    ->fontFamily('mono')
                    ->description(fn (Coupon $record): string => $record->name),
                TextColumn::make('discount')
                    ->state(fn (Coupon $record): string => $record->describe()),
                TextColumn::make('times_redeemed')
                    ->label('Used')
                    ->formatStateUsing(fn (Coupon $record): string => $record->max_redemptions === null
                        ? (string) $record->times_redeemed
                        : "{$record->times_redeemed} of {$record->max_redemptions}")
                    ->sortable(),
                TextColumn::make('expires_at')
                    ->label('Valid until')
                    ->dateTime()
                    ->placeholder('No end')
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->color(fn (string $state): string => $state === 'active' ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('status')->options(['active' => 'Active', 'archived' => 'Archived']),
            ])
            ->recordActions([
                EditAction::make()
                    ->mutateRecordDataUsing(fn (array $data): array => [...$data, 'kind' => ($data['percent_off'] ?? null) === null ? 'amount' : 'percent'])
                    ->mutateDataUsing(fn (array $data): array => self::normalise($data))
                    ->using(function (Coupon $record, array $data): Coupon {
                        $before = self::auditSnapshot($record);
                        $record->update($data);
                        $changes = Audit::diff($before, self::auditSnapshot($record));

                        if ($changes !== []) {
                            Audit::admin('admin.coupon.updated', $record, $changes, summary: $record->code);
                        }

                        return $record;
                    }),
                DeleteAction::make()
                    ->after(fn (Coupon $record) => Audit::admin('admin.coupon.deleted', $record, ['code' => $record->code], summary: $record->code)),
            ]);
    }

    /**
     * A coupon somebody used is archived, never deleted: invoices point at it.
     */
    protected static function abilities(?Model $record): array
    {
        $deletable = $record instanceof Coupon && (int) $record->times_redeemed === 0;

        return ['viewAny', 'create', 'update', ...($deletable ? ['delete'] : [])];
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCoupons::route('/'),
        ];
    }

    /**
     * Form data as the table stores it: one kind of discount, never both.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalise(array $data): array
    {
        $kind = Arr::pull($data, 'kind');

        // Fields locked on a used coupon are not submitted: leave them alone.
        if ($kind === 'amount') {
            $data['percent_off'] = null;
        } elseif ($kind === 'percent') {
            $data['amount_off_minor'] = null;
            $data['currency'] = null;
        }

        if (array_key_exists('duration', $data) && $data['duration'] !== Coupon::REPEATING) {
            $data['duration_months'] = null;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function auditSnapshot(Coupon $coupon): array
    {
        return Arr::only($coupon->attributesToArray(), [
            'code', 'name', 'percent_off', 'amount_off_minor', 'currency', 'duration', 'duration_months',
            'max_redemptions', 'plan_ids', 'starts_at', 'expires_at', 'status',
        ]);
    }

    /**
     * @return array<string, string>
     */
    private static function currencies(): array
    {
        $currencies = array_map('strval', (array) config('billing.currencies', ['MYR', 'USD']));

        return array_combine($currencies, $currencies);
    }
}
