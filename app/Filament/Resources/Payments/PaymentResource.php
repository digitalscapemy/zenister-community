<?php

namespace App\Filament\Resources\Payments;

use App\Billing\Money;
use App\Billing\Subscriptions;
use App\Enums\PaymentStatus;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Support\AuthorizesAsSuperadmin;
use App\Models\Payment;
use App\Support\Cloud;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Every attempt to take money: the ones that went through, the ones that
 * failed ("Failed only"), and what was refunded.
 */
class PaymentResource extends Resource
{
    use AuthorizesAsSuperadmin;

    // Billing is off on a self-hosted copy.
    protected static function inEdition(): bool
    {
        return Cloud::billingEnabled();
    }

    protected static ?string $model = Payment::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 50;

    /**
     * Failed payments of the last week, as a number next to the menu item.
     */
    public static function getNavigationBadge(): ?string
    {
        $failed = Payment::query()->where('status', PaymentStatus::Failed->value)->where('created_at', '>=', now()->subWeek())->count();

        return $failed > 0 ? (string) $failed : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): string
    {
        return 'Failed payments in the last 7 days';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['team', 'invoice']))
            ->columns([
                TextColumn::make('created_at')
                    ->label('When')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('team.name')
                    ->label('Workspace')
                    ->searchable()
                    ->placeholder('Deleted workspace'),
                TextColumn::make('invoice.number')
                    ->label('Invoice')
                    ->fontFamily('mono')
                    ->searchable()
                    ->placeholder('None yet'),
                TextColumn::make('amount_minor')
                    ->label('Amount')
                    ->formatStateUsing(fn (Payment $record): string => Money::format($record->amount_minor, $record->currency))
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('refunded_minor')
                    ->label('Refunded')
                    ->formatStateUsing(fn (Payment $record): string => $record->refunded_minor > 0 ? Money::format($record->refunded_minor, $record->currency) : '')
                    ->alignEnd(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (PaymentStatus $state): string => $state->label())
                    ->color(fn (PaymentStatus $state): string => match ($state) {
                        PaymentStatus::Succeeded => 'success',
                        PaymentStatus::Failed => 'danger',
                        PaymentStatus::Pending => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('gateway')
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->description(fn (Payment $record): ?string => $record->method),
                TextColumn::make('failure_message')
                    ->label('Why it failed')
                    ->placeholder('')
                    ->wrap()
                    ->description(fn (Payment $record): ?string => $record->failure_code),
                TextColumn::make('gateway_payment_id')
                    ->label('Gateway reference')
                    ->fontFamily('mono')
                    ->copyable()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('failed')
                    ->label('Failed only')
                    ->query(fn (Builder $query): Builder => $query->where('status', PaymentStatus::Failed->value)),
                SelectFilter::make('status')
                    ->options(collect(PaymentStatus::cases())
                        ->mapWithKeys(fn (PaymentStatus $status): array => [$status->value => $status->label()])
                        ->all()),
                SelectFilter::make('gateway')
                    ->options(['stripe' => 'Stripe', 'chip' => 'CHIP', 'manual' => 'Manual']),
            ])
            ->recordActions([
                self::refundAction(),
            ]);
    }

    /**
     * Give money back, in full or in part, through the gateway that took it.
     */
    public static function refundAction(): Action
    {
        return Action::make('refund')
            ->label('Refund')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->visible(fn (Payment $record): bool => $record->refundableMinor() > 0)
            ->modalHeading(fn (Payment $record): string => 'Refund '.Money::format($record->amount_minor, $record->currency).'?')
            ->modalDescription('The money goes back the way it came. The subscription is not changed: cancel it under Subscriptions if it should end.')
            ->modalSubmitActionLabel('Refund')
            ->fillForm(fn (Payment $record): array => ['amount_minor' => $record->refundableMinor()])
            ->schema([
                TextInput::make('amount_minor')
                    ->label('Amount (sen / cents)')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(fn (Payment $record): int => $record->refundableMinor())
                    ->required()
                    ->helperText(fn (Payment $record): string => 'Up to '.Money::format($record->refundableMinor(), $record->currency).'. 4900 = 49.00'),
                Textarea::make('reason')
                    ->rows(2)
                    ->required()
                    ->maxLength(500),
            ])
            ->action(fn (Payment $record, array $data) => SubscriptionResource::run(
                fn (Subscriptions $subscriptions) => $subscriptions->refund($record, (int) $data['amount_minor'], (string) $data['reason']),
                'Refunded',
            ));
    }

    /**
     * Payments are a record: never edited, never deleted.
     */
    protected static function abilities(?Model $record): array
    {
        return ['viewAny'];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPayments::route('/'),
        ];
    }
}
