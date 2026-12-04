<?php

namespace App\Filament\Resources\Teams;

use App\Actions\Admin\OverrideLimits;
use App\Actions\Billing\AssignPlan;
use App\Audit\Audit;
use App\Billing\Exceptions\BillingException;
use App\Billing\Subscriptions;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Plan;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

/**
 * Things an admin can do to a workspace. Used in the workspaces table and
 * on the workspace page.
 */
class TeamActions
{
    /**
     * @return list<Action>
     */
    public static function all(): array
    {
        return [
            self::changePlan(),
            self::grantPlan(),
            self::overrideLimits(),
        ];
    }

    /**
     * Move the workspace to another plan without charging anything.
     */
    public static function changePlan(): Action
    {
        return Action::make('changePlan')
            ->label('Change plan')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->modalDescription('The workspace moves to the chosen plan right away, without a charge. Its current subscription is ended, at the payment gateway too; no money is given back by this.')
            ->modalSubmitActionLabel('Change plan')
            ->fillForm(fn (Team $record): array => [
                'plan_id' => app(Entitlements::class)->for($record)->subscription()?->plan_id,
            ])
            ->schema([
                Select::make('plan_id')
                    ->label('Plan')
                    ->options(fn (): array => Plan::query()->orderBy('sort')->orderBy('name')->pluck('name', 'id')->all())
                    ->required()
                    ->native(false),
            ])
            ->action(function (Team $record, array $data): void {
                $plan = Plan::query()->whereKey((string) $data['plan_id'])->firstOrFail();
                $current = app(Entitlements::class)->for($record)->subscription()?->plan;

                if ($current?->id === $plan->id) {
                    Notification::make()->info()->title("Already on {$plan->name}")->send();

                    return;
                }

                // A plan the workspace pays for must stop being charged first.
                try {
                    app(Subscriptions::class)->asAdmin(fn (Subscriptions $subscriptions) => $subscriptions->stopCharging($record));
                } catch (BillingException $e) {
                    Notification::make()->danger()->title('Plan not changed')->body($e->getMessage())->send();

                    return;
                }

                DB::transaction(function () use ($record, $plan, $current): void {
                    app(AssignPlan::class)->handle($record, $plan);

                    Audit::admin('admin.workspace.plan_changed', $record, [
                        'from' => $current?->key,
                        'to' => $plan->key,
                    ], team: $record, summary: "{$record->name}: ".($current->name ?? 'no plan')." to {$plan->name}", by: self::admin());
                });

                app(Entitlements::class)->forget($record);

                Notification::make()->success()->title("Moved to {$plan->name}")->send();
            });
    }

    /**
     * Give the workspace a plan at no charge, optionally until a date. A
     * paid plan it has is cancelled at its gateway first.
     */
    public static function grantPlan(): Action
    {
        return Action::make('grantPlan')
            ->label('Give a plan')
            ->icon(Heroicon::OutlinedGift)
            ->modalHeading(fn (Team $record): string => "Give {$record->name} a plan")
            ->modalDescription('The workspace gets the plan right away and is not charged for it. If it pays for a plan now, that subscription is cancelled at the gateway; no money is given back by this. When the date passes, the workspace goes back to the default plan.')
            ->modalSubmitActionLabel('Give plan')
            ->schema([
                Select::make('plan_id')
                    ->label('Plan')
                    ->options(fn (): array => Plan::query()->orderBy('sort')->orderBy('name')->pluck('name', 'id')->all())
                    ->required()
                    ->native(false),
                DateTimePicker::make('until')
                    ->label('Until')
                    ->native(false)
                    ->seconds(false)
                    ->minDate(now())
                    ->helperText('Leave blank for no end date.'),
                Textarea::make('note')
                    ->label('Why')
                    ->rows(2)
                    ->required()
                    ->maxLength(500),
            ])
            ->action(function (Team $record, array $data): void {
                $plan = Plan::query()->whereKey((string) $data['plan_id'])->firstOrFail();

                SubscriptionResource::run(fn (Subscriptions $subscriptions) => $subscriptions->grant(
                    $record,
                    $plan,
                    filled($data['until'] ?? null) ? CarbonImmutable::parse((string) $data['until']) : null,
                    (string) $data['note'],
                ), "{$plan->name} given");

                app(Entitlements::class)->forget($record);
            });
    }

    /**
     * Edit `teams.limit_overrides`: per-workspace values that win over the plan.
     */
    public static function overrideLimits(): Action
    {
        return Action::make('overrideLimits')
            ->label('Limit overrides')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalDescription('Overrides apply to this workspace only and win over its plan. Remove a row to go back to the plan value.')
            ->modalSubmitActionLabel('Save overrides')
            ->fillForm(fn (Team $record): array => ['overrides' => self::overridesToRows($record)])
            ->schema([
                Repeater::make('overrides')
                    ->hiddenLabel()
                    ->addActionLabel('Add override')
                    ->defaultItems(0)
                    ->reorderable(false)
                    ->columns(3)
                    ->schema([
                        Select::make('key')
                            ->label('Entitlement')
                            ->options(self::keyOptions())
                            ->required()
                            ->live()
                            ->distinct()
                            ->native(false),
                        TextInput::make('limit')
                            ->label('Value')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->placeholder('Unlimited')
                            ->helperText('Leave blank for unlimited.')
                            ->visible(fn (Get $get): bool => Limit::tryFrom((string) $get('key')) !== null),
                        Toggle::make('allowed')
                            ->label('Allowed')
                            ->inline(false)
                            ->visible(fn (Get $get): bool => Feature::tryFrom((string) $get('key')) !== null),
                        DateTimePicker::make('expires_at')
                            ->label('Expires')
                            ->helperText('Optional.')
                            ->native(false)
                            ->seconds(false),
                    ]),
            ])
            ->action(function (Team $record, array $data): void {
                $overrides = array_map(fn (array $row): array => [
                    'key' => $row['key'] ?? null,
                    'value' => Feature::tryFrom((string) ($row['key'] ?? '')) !== null
                        ? (bool) ($row['allowed'] ?? false)
                        : ($row['limit'] ?? null),
                    'expires_at' => $row['expires_at'] ?? null,
                ], array_values($data['overrides'] ?? []));

                app(OverrideLimits::class)->handle($record, $overrides, self::admin());

                Notification::make()->success()->title('Overrides saved')->send();
            });
    }

    private static function admin(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private static function keyOptions(): array
    {
        $limits = [];

        foreach (Limit::cases() as $limit) {
            $limits[$limit->value] = ucfirst($limit->label()).($limit === Limit::MediaStorage ? ' (GB)' : '');
        }

        $features = [];

        foreach (Feature::cases() as $feature) {
            $features[$feature->value] = $feature->label();
        }

        return ['Limits' => $limits, 'Features' => $features];
    }

    /**
     * @return list<array{key: string, limit: mixed, allowed: bool, expires_at: mixed}>
     */
    private static function overridesToRows(Team $team): array
    {
        $rows = [];

        foreach ($team->limit_overrides ?? [] as $key => $override) {
            if (! is_array($override) || ! array_key_exists('value', $override)) {
                continue;
            }

            $isFeature = Feature::tryFrom((string) $key) !== null;

            $rows[] = [
                'key' => (string) $key,
                'limit' => $isFeature ? null : $override['value'],
                'allowed' => $isFeature && $override['value'] === true,
                'expires_at' => $override['expires_at'] ?? null,
            ];
        }

        return $rows;
    }
}
