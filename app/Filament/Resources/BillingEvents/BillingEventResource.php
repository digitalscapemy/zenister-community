<?php

namespace App\Filament\Resources\BillingEvents;

use App\Audit\Audit;
use App\Billing\Data\GatewayEvent;
use App\Billing\Exceptions\BillingException;
use App\Billing\GatewayEvents;
use App\Filament\Resources\BillingEvents\Pages\ListBillingEvents;
use App\Filament\Support\AuthorizesAsSuperadmin;
use App\Models\BillingEvent;
use App\Support\Cloud;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Throwable;
use UnitEnum;

/**
 * The gateway event log: every webhook Stripe and CHIP sent, what billing
 * made of it, and what was kept of it. A failed or skipped event can be
 * run again from here; nothing can be edited or removed.
 */
class BillingEventResource extends Resource
{
    use AuthorizesAsSuperadmin;

    // Billing is off on a self-hosted copy.
    protected static function inEdition(): bool
    {
        return Cloud::billingEnabled();
    }

    protected static ?string $model = BillingEvent::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 60;

    protected static ?string $navigationLabel = 'Gateway events';

    protected static ?string $slug = 'gateway-events';

    protected static ?string $modelLabel = 'gateway event';

    protected static ?string $pluralModelLabel = 'gateway events';

    /** @var array<string, string> */
    public const STATUSES = [
        BillingEvent::RECEIVED => 'Received',
        BillingEvent::PROCESSED => 'Processed',
        BillingEvent::IGNORED => 'Ignored',
        BillingEvent::FAILED => 'Failed',
    ];

    /**
     * The number of failed events, on the navigation item.
     */
    public static function getNavigationBadge(): ?string
    {
        $failed = BillingEvent::query()->where('status', BillingEvent::FAILED)->count();

        return $failed > 0 ? (string) $failed : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columns(2)
                    ->schema([
                        TextEntry::make('gateway')
                            ->formatStateUsing(fn (string $state): string => self::gatewayLabel($state)),
                        TextEntry::make('status')
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                            ->color(fn (string $state): string => self::statusColor($state)),
                        TextEntry::make('type')
                            ->label('Gateway event type')
                            ->fontFamily(FontFamily::Mono)
                            ->copyable(),
                        TextEntry::make('kind')
                            ->label('What billing read it as')
                            ->formatStateUsing(fn (string $state): string => self::kindLabel($state)),
                        TextEntry::make('event_id')
                            ->label('Event ID')
                            ->fontFamily(FontFamily::Mono)
                            ->copyable()
                            ->columnSpanFull(),
                        TextEntry::make('occurred_at')
                            ->label('Happened')
                            ->dateTime('Y-m-d H:i:s T')
                            ->placeholder('Unknown'),
                        TextEntry::make('created_at')
                            ->label('Received')
                            ->dateTime('Y-m-d H:i:s T'),
                        TextEntry::make('processed_at')
                            ->label('Last handled')
                            ->dateTime('Y-m-d H:i:s T')
                            ->placeholder('Not yet'),
                        TextEntry::make('attempts'),
                        TextEntry::make('error')
                            ->color('danger')
                            ->placeholder('None')
                            ->columnSpanFull(),
                        TextEntry::make('payload_json')
                            ->label('Payload')
                            ->helperText('What was kept of the event. Card details and the token of a saved card are never stored.')
                            ->state(fn (BillingEvent $record): string => (string) json_encode($record->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                            ->fontFamily(FontFamily::Mono)
                            ->extraAttributes(['style' => 'white-space: pre-wrap; word-break: break-word;'])
                            ->copyable()
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Received')
                    ->dateTime('Y-m-d H:i:s')
                    ->sortable(),
                TextColumn::make('gateway')
                    ->formatStateUsing(fn (string $state): string => self::gatewayLabel($state)),
                TextColumn::make('type')
                    ->fontFamily(FontFamily::Mono)
                    ->searchable()
                    ->description(fn (BillingEvent $record): string => self::kindLabel($record->kind)),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => self::statusColor($state)),
                TextColumn::make('attempts')
                    ->alignEnd()
                    ->toggleable(),
                TextColumn::make('error')
                    ->limit(60)
                    ->wrap()
                    ->placeholder('')
                    ->color('danger'),
                TextColumn::make('event_id')
                    ->label('Event ID')
                    ->fontFamily(FontFamily::Mono)
                    ->searchable()
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('processed_at')
                    ->label('Last handled')
                    ->dateTime('Y-m-d H:i:s')
                    ->placeholder('Not yet')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('gateway')
                    ->options(['stripe' => 'Stripe', 'chip' => 'CHIP']),
                SelectFilter::make('status')
                    ->options(self::STATUSES),
                SelectFilter::make('type')
                    ->options(fn (): array => BillingEvent::query()
                        ->select('type')
                        ->distinct()
                        ->orderBy('type')
                        ->pluck('type', 'type')
                        ->all())
                    ->searchable(),
            ])
            ->recordActions([
                ViewAction::make()
                    ->modalHeading(fn (BillingEvent $record): string => $record->type)
                    ->modalWidth(Width::FourExtraLarge),
                self::reprocessAction(),
            ]);
    }

    /**
     * Run a failed or skipped event again, from what the log kept of it.
     */
    public static function reprocessAction(): Action
    {
        return Action::make('reprocess')
            ->label('Process again')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->visible(fn (BillingEvent $record): bool => app(GatewayEvents::class)->canReprocess($record))
            ->requiresConfirmation()
            ->modalHeading(fn (BillingEvent $record): string => "Process {$record->type} again?")
            ->modalDescription('Billing applies the event as if the gateway had sent it again. Events are safe to repeat: a payment or a subscription change that was already recorded is not recorded twice. A saved payment method cannot be restored this way, because card details are never kept in the log.')
            ->modalSubmitActionLabel('Process again')
            ->action(function (BillingEvent $record): void {
                try {
                    $result = app(GatewayEvents::class)->reprocess($record);
                } catch (BillingException $e) {
                    Notification::make()->danger()->title('Not done')->body($e->getMessage())->send();

                    return;
                } catch (Throwable $e) {
                    report($e);

                    Audit::admin('admin.billing_event.reprocessed', $record, [
                        'gateway' => $record->gateway, 'type' => $record->type, 'result' => BillingEvent::FAILED,
                    ], summary: "{$record->type} failed again");

                    Notification::make()->danger()->title('It failed again')->body(mb_substr($e->getMessage(), 0, 300))->send();

                    return;
                }

                Audit::admin('admin.billing_event.reprocessed', $record, [
                    'gateway' => $record->gateway, 'type' => $record->type, 'result' => $result->status,
                ], summary: "{$record->type} {$result->status}");

                $result->status === BillingEvent::PROCESSED
                    ? Notification::make()->success()->title('Event applied')->send()
                    : Notification::make()->warning()->title('Nothing to do')->body('Billing had nothing to change for this event: what it is about is unknown here, or newer news has already been applied.')->send();
            });
    }

    /**
     * A record of what arrived: looked at, never edited or removed.
     */
    protected static function abilities(?Model $record): array
    {
        return ['viewAny', 'view'];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBillingEvents::route('/'),
        ];
    }

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            GatewayEvent::PAYMENT_SUCCEEDED => 'Payment succeeded',
            GatewayEvent::PAYMENT_FAILED => 'Payment failed',
            GatewayEvent::SUBSCRIPTION_SYNCED => 'Subscription updated',
            GatewayEvent::SUBSCRIPTION_ENDED => 'Subscription ended',
            GatewayEvent::CHECKOUT_COMPLETED => 'Checkout completed',
            GatewayEvent::METHOD_SAVED => 'Payment method saved',
            GatewayEvent::REFUNDED => 'Refund',
            GatewayEvent::IGNORED => 'Not used by billing',
            default => ucfirst(str_replace('_', ' ', $kind)),
        };
    }

    private static function gatewayLabel(string $gateway): string
    {
        return $gateway === 'chip' ? 'CHIP' : ucfirst($gateway);
    }

    private static function statusColor(string $status): string
    {
        return match ($status) {
            BillingEvent::PROCESSED => 'success',
            BillingEvent::FAILED => 'danger',
            BillingEvent::RECEIVED => 'warning',
            default => 'gray',
        };
    }
}
