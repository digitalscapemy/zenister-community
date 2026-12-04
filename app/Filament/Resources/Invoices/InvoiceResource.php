<?php

namespace App\Filament\Resources\Invoices;

use App\Billing\Money;
use App\Billing\Subscriptions;
use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Support\AuthorizesAsSuperadmin;
use App\Models\Invoice;
use App\Support\Cloud;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Every invoice that was issued: the ones Zenister writes for CHIP, and
 * copies of the ones Stripe writes.
 */
class InvoiceResource extends Resource
{
    use AuthorizesAsSuperadmin;

    // Billing is off on a self-hosted copy.
    protected static function inEdition(): bool
    {
        return Cloud::billingEnabled();
    }

    protected static ?string $model = Invoice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 40;

    protected static ?string $recordTitleAttribute = 'number';

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('number')
            ->defaultSort('issued_at', 'desc')
            // Drafts are not invoices yet: a checkout somebody may never finish.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotNull('number')->with('team'))
            ->columns([
                TextColumn::make('number')
                    ->searchable()
                    ->fontFamily('mono')
                    ->copyable(),
                TextColumn::make('team.name')
                    ->label('Workspace')
                    ->searchable()
                    ->placeholder('Deleted workspace'),
                TextColumn::make('kind')
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        Invoice::KIND_SUBSCRIPTION => 'First payment',
                        Invoice::KIND_RENEWAL => 'Renewal',
                        Invoice::KIND_PRORATION => 'Upgrade',
                        default => 'Other',
                    }),
                TextColumn::make('total_minor')
                    ->label('Total')
                    ->formatStateUsing(fn (Invoice $record): string => Money::format($record->total_minor, $record->currency))
                    ->alignEnd()
                    ->sortable(),
                TextColumn::make('tax_minor')
                    ->label('Tax')
                    ->formatStateUsing(fn (Invoice $record): string => Money::format($record->tax_minor, $record->currency))
                    ->alignEnd(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (InvoiceStatus $state): string => $state->label())
                    ->color(fn (InvoiceStatus $state): string => match ($state) {
                        InvoiceStatus::Paid => 'success',
                        InvoiceStatus::Open => 'warning',
                        InvoiceStatus::Uncollectible => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('gateway')
                    ->formatStateUsing(fn (string $state): string => ucfirst($state)),
                TextColumn::make('issued_at')
                    ->label('Issued')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('paid_at')
                    ->label('Paid')
                    ->dateTime()
                    ->placeholder('')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(InvoiceStatus::cases())
                        ->mapWithKeys(fn (InvoiceStatus $status): array => [$status->value => $status->label()])
                        ->all()),
                SelectFilter::make('gateway')
                    ->options(['stripe' => 'Stripe', 'chip' => 'CHIP', 'manual' => 'Manual']),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Open')
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->url(fn (Invoice $record): string => route('billing.invoices.admin', ['invoice' => $record->id]), shouldOpenInNewTab: true),
                // No PDF is made on the server: the page opens the print window, where "Save as PDF" gives the file.
                Action::make('pdf')
                    ->label('PDF')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->url(fn (Invoice $record): string => route('billing.invoices.admin', ['invoice' => $record->id, 'print' => 1]), shouldOpenInNewTab: true),
                Action::make('hosted')
                    ->label('At Stripe')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->visible(fn (Invoice $record): bool => filled($record->hosted_url))
                    ->url(fn (Invoice $record): ?string => $record->hosted_url, shouldOpenInNewTab: true),
                self::markPaidAction(),
            ]);
    }

    /**
     * An open invoice that was paid outside the gateway (a bank transfer).
     */
    public static function markPaidAction(): Action
    {
        return Action::make('markPaid')
            ->label('Mark as paid')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->visible(fn (Invoice $record): bool => $record->status === InvoiceStatus::Open && $record->gateway !== 'stripe')
            ->modalHeading(fn (Invoice $record): string => "Mark {$record->number} as paid?")
            ->modalDescription('For money that arrived another way. The subscription carries on as if the invoice had been charged, and a past-due plan becomes active again.')
            ->modalSubmitActionLabel('Mark as paid')
            ->schema([
                Textarea::make('reason')
                    ->label('How was it paid?')
                    ->rows(2)
                    ->required()
                    ->maxLength(500),
            ])
            ->action(fn (Invoice $record, array $data) => SubscriptionResource::run(
                fn (Subscriptions $subscriptions) => $subscriptions->markInvoicePaid($record, (string) $data['reason']),
                'Invoice marked as paid',
            ));
    }

    /**
     * Invoices are a record: never edited, never deleted.
     */
    protected static function abilities(?Model $record): array
    {
        return ['viewAny'];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInvoices::route('/'),
        ];
    }
}
