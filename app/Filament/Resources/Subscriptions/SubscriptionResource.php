<?php

namespace App\Filament\Resources\Subscriptions;

use App\Billing\Exceptions\BillingException;
use App\Billing\Money;
use App\Billing\Subscriptions;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Support\AuthorizesAsSuperadmin;
use App\Models\Plan;
use App\Models\Subscription;
use App\Support\Cloud;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Every subscription, live and ended. Changes go through
 * App\Billing\Subscriptions, the same as the ones a workspace owner makes.
 */
class SubscriptionResource extends Resource
{
    use AuthorizesAsSuperadmin;

    // Billing is off on a self-hosted copy.
    protected static function inEdition(): bool
    {
        return Cloud::billingEnabled();
    }

    protected static ?string $model = Subscription::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 30;

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['team', 'plan', 'price', 'coupon']))
            ->columns([
                TextColumn::make('team.name')
                    ->label('Workspace')
                    ->searchable()
                    ->placeholder('Deleted workspace')
                    ->description(fn (Subscription $record): string => $record->team->slug),
                TextColumn::make('plan.name')
                    ->label('Plan')
                    ->badge(),
                TextColumn::make('price')
                    ->label('Price')
                    ->state(fn (Subscription $record): ?string => $record->price === null
                        ? null
                        : Money::format($record->price->amount_minor, $record->price->currency).' / '.$record->price->interval)
                    ->placeholder('No charge'),
                TextColumn::make('gateway')
                    ->formatStateUsing(fn (string $state): string => $state === 'manual' ? 'None' : ucfirst($state)),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (SubscriptionStatus $state): string => self::statusLabel($state))
                    ->color(fn (SubscriptionStatus $state): string => match ($state) {
                        SubscriptionStatus::Active => 'success',
                        SubscriptionStatus::Trialing => 'info',
                        SubscriptionStatus::PastDue => 'danger',
                        default => 'gray',
                    }),
                IconColumn::make('cancel_at_period_end')
                    ->label('Cancelled')
                    ->boolean(),
                TextColumn::make('current_period_end')
                    ->label('Period ends')
                    ->dateTime()
                    ->placeholder('Open-ended')
                    ->sortable(),
                TextColumn::make('grace_ends_at')
                    ->label('Grace ends')
                    ->dateTime()
                    ->placeholder('')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('dunning_step')
                    ->label('Retries')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('coupon.code')
                    ->label('Coupon')
                    ->placeholder('')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Started')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Filter::make('live')
                    ->label('Live only')
                    ->query(fn (Builder $query): Builder => $query->whereNotIn('status', array_column(SubscriptionStatus::ended(), 'value')))
                    ->default(),
                Filter::make('paid')
                    ->label('Paid plans only')
                    ->query(fn (Builder $query): Builder => $query->where('gateway', '!=', 'manual')),
                SelectFilter::make('status')
                    ->options(collect(SubscriptionStatus::cases())
                        ->mapWithKeys(fn (SubscriptionStatus $status): array => [$status->value => self::statusLabel($status)])
                        ->all()),
                SelectFilter::make('gateway')
                    ->options(['stripe' => 'Stripe', 'chip' => 'CHIP', 'manual' => 'None']),
                SelectFilter::make('plan_id')
                    ->label('Plan')
                    ->options(fn (): array => Plan::query()->orderBy('sort')->pluck('name', 'id')->all()),
            ])
            ->recordActions([
                ActionGroup::make([
                    self::cancelAction(),
                    self::resumeAction(),
                ]),
            ]);
    }

    /**
     * Cancel a paid plan or a trial: at the end of the paid period, or now.
     */
    public static function cancelAction(): Action
    {
        return Action::make('cancel')
            ->label('Cancel')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Subscription $record): bool => $record->status->isLive() && ($record->isPaid() || ! $record->plan->is_default))
            ->modalHeading(fn (Subscription $record): string => "Cancel {$record->plan->name} for {$record->team->name}?")
            ->modalDescription('At the gateway too: nothing more is charged. No money is given back by cancelling; refund a payment under Payments.')
            ->modalSubmitActionLabel('Cancel subscription')
            ->schema([
                Select::make('when')
                    ->options([
                        'period_end' => 'When the paid period ends',
                        'now' => 'Right now: the workspace goes back to the default plan',
                    ])
                    ->default('period_end')
                    ->required()
                    ->native(false)
                    ->selectablePlaceholder(false),
                Textarea::make('reason')
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->action(function (Subscription $record, array $data): void {
                self::run(fn (Subscriptions $subscriptions) => $subscriptions->cancel(
                    $record,
                    filled($data['reason'] ?? null) ? 'Admin: '.$data['reason'] : 'Cancelled by an admin',
                    ($data['when'] ?? 'period_end') !== 'now',
                ), 'Subscription cancelled');
            });
    }

    public static function resumeAction(): Action
    {
        return Action::make('resume')
            ->label('Undo cancellation')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->visible(fn (Subscription $record): bool => $record->status->isLive() && $record->cancel_at_period_end)
            ->requiresConfirmation()
            ->modalDescription('The plan renews again at the end of the period.')
            ->action(fn (Subscription $record) => self::run(fn (Subscriptions $subscriptions) => $subscriptions->resume($record), 'Cancellation undone'));
    }

    /**
     * Run a billing change as the signed-in admin, and say how it went.
     *
     * @param  callable(Subscriptions): mixed  $change
     */
    public static function run(callable $change, string $done): void
    {
        try {
            app(Subscriptions::class)->asAdmin(fn (Subscriptions $subscriptions) => $change($subscriptions));
        } catch (BillingException $e) {
            Notification::make()->danger()->title('Not done')->body($e->getMessage())->send();

            return;
        }

        Notification::make()->success()->title($done)->send();
    }

    /**
     * Subscriptions are never edited by hand or deleted here.
     */
    protected static function abilities(?Model $record): array
    {
        return ['viewAny'];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSubscriptions::route('/'),
        ];
    }

    private static function statusLabel(SubscriptionStatus $status): string
    {
        return ucfirst(str_replace('_', ' ', $status->value));
    }
}
