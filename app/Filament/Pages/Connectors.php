<?php

namespace App\Filament\Pages;

use App\Actions\Admin\SaveConnectorApp;
use App\Connectors\ConnectorApps;
use App\Connectors\ConnectorCatalog;
use App\Connectors\ConnectorDefinition;
use App\Enums\ConnectorReviewStatus;
use App\Filament\Support\FieldForm;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * Every platform Zenister connects to, with its developer app credentials
 * and switches. The rows and the form come from ConnectorCatalog.
 */
class Connectors extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.connectors';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static string|UnitEnum|null $navigationGroup = 'Connectors';

    protected static ?int $navigationSort = 10;

    protected ?string $subheading = 'Set up the developer app for each platform, then switch the connector on. Secrets are encrypted and never shown again.';

    /**
     * A second gate, on top of the panel's own.
     */
    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->canAccessAdmin();
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search): Collection => $this->records($search))
            ->columns([
                TextColumn::make('name')
                    ->label('Platform')
                    ->weight('medium')
                    ->description(fn (array $record): string => $record['channel'])
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::statusLabel($state))
                    ->color(fn (string $state): string => self::statusColor($state)),
                TextColumn::make('auth')
                    ->label('How people connect')
                    ->wrap(),
                TextColumn::make('capabilities')
                    ->label('Capabilities on')
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->badge()
                    ->color('gray')
                    ->placeholder('None'),
                TextColumn::make('review')
                    ->label('App review')
                    ->placeholder('Not needed'),
            ])
            ->recordActions([
                $this->configureRow(),
                $this->clearRow(),
            ])
            ->paginated(false);
    }

    private function configureRow(): Action
    {
        return Action::make('configure')
            ->label('Configure')
            ->icon(Heroicon::OutlinedCog6Tooth)
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (array $record): string => $record['name'])
            ->modalDescription(fn (array $record): string => $record['auth'])
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (array $record): array => $this->formState($record['platform']))
            ->schema(fn (array $record): array => $this->formSchema($record['platform']))
            ->action(function (array $data, array $record): void {
                $platform = $record['platform'];
                $wantsEnabled = (bool) ($data['enabled'] ?? false);

                $connector = app(SaveConnectorApp::class)->handle(
                    $platform,
                    $data['credentials'] ?? [],
                    $data,
                    $this->admin(),
                );

                // The rows were read before the save; read them again.
                $this->flushCachedTableRecords();

                if ($wantsEnabled && ! $connector->enabled) {
                    Notification::make()
                        ->warning()
                        ->title('Saved, but not enabled')
                        ->body('Fill in every required credential before switching this connector on.')
                        ->send();

                    return;
                }

                Notification::make()->success()->title("{$record['name']} saved")->send();
            });
    }

    private function clearRow(): Action
    {
        return Action::make('clear')
            ->label('Clear')
            ->icon(Heroicon::OutlinedTrash)
            ->iconButton()
            ->tooltip('Clear credentials')
            ->color('danger')
            ->visible(fn (array $record): bool => $record['has_app'])
            ->requiresConfirmation()
            ->modalHeading(fn (array $record): string => "Clear {$record['name']} credentials?")
            ->modalDescription('The saved credentials are removed and the connector is switched off. New connections stop working until it is set up again.')
            ->action(function (array $record): void {
                app(SaveConnectorApp::class)->clear($record['platform'], $this->admin());
                $this->flushCachedTableRecords();

                Notification::make()->success()->title("{$record['name']} cleared")->send();
            });
    }

    /**
     * @return Collection<string, mixed>
     */
    private function records(?string $search): Collection
    {
        $apps = app(ConnectorApps::class);

        return collect(app(ConnectorCatalog::class)->all())
            ->filter(fn (ConnectorDefinition $definition): bool => blank($search)
                || Str::contains($definition->name, $search, ignoreCase: true))
            ->map(function (ConnectorDefinition $definition) use ($apps): array {
                $connector = $apps->connector($definition->platform);
                $status = $apps->status($definition->platform);

                return [
                    'platform' => $definition->platform,
                    'name' => $definition->name,
                    'channel' => $definition->channel,
                    'auth' => $definition->authLabel(),
                    'status' => $status,
                    'capabilities' => $status === ConnectorApps::STATUS_ENABLED
                        ? array_values(array_filter(
                            $definition->capabilities,
                            fn (string $capability): bool => (bool) $connector->getAttribute("{$capability}_enabled"),
                        ))
                        : [],
                    'review' => $definition->appReview ? $connector->review_status->label() : null,
                    'has_app' => $apps->activeApp($definition->platform) !== null,
                ];
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function formState(string $platform): array
    {
        $definition = $this->definition($platform);
        $apps = app(ConnectorApps::class);
        $connector = $apps->connector($platform);

        return [
            // Secrets are left out: they are never sent back to the browser.
            'credentials' => FieldForm::fillable($definition->credentialFields, $apps->credentials($platform)),
            'enabled' => $connector->enabled,
            'publish_enabled' => $connector->publish_enabled,
            'inbox_enabled' => $connector->inbox_enabled,
            'insights_enabled' => $connector->insights_enabled,
            'api_version' => $connector->api_version,
            'review_status' => $connector->review_status->value,
            'review_notes' => $connector->review_notes,
        ];
    }

    /**
     * @return list<Component>
     */
    private function formSchema(string $platform): array
    {
        $definition = $this->definition($platform);
        $apps = app(ConnectorApps::class);
        $app = $apps->activeApp($platform);
        $saved = $app->credentials ?? [];

        $stored = [];

        foreach ($definition->credentialFields as $field) {
            $stored[$field->name] = filled($saved[$field->name] ?? null);
        }

        $setup = [];

        if ($definition->redirectPath() !== null) {
            $setup[] = FieldForm::copyable('redirect_url', 'Redirect (callback) URL', url($definition->redirectPath()))
                ->helperText('Paste this into the platform\'s developer console.');
        }

        if ($definition->hasWebhook) {
            $setup[] = $app === null
                ? TextEntry::make('webhook_url')->label('Webhook URL')->state('Save once to generate the webhook URL.')
                : FieldForm::copyable('webhook_url', 'Webhook URL', url((string) $definition->webhookPath($app->id)));
        }

        foreach ($definition->scopes as $capability => $scopes) {
            $setup[] = TextEntry::make("scopes_{$capability}")
                ->label('Scopes for '.$capability)
                ->state($scopes)
                ->badge()
                ->color('gray');
        }

        if ($definition->consoleUrl !== null) {
            $setup[] = TextEntry::make('console_url')
                ->label('Developer console')
                ->state($definition->consoleUrl)
                ->url($definition->consoleUrl, shouldOpenInNewTab: true)
                ->color('primary');
        }

        $switches = [
            Toggle::make('enabled')
                ->label('Connector enabled')
                ->helperText('Off: greyed out in Channels, and existing channels are paused.'),
        ];

        foreach (ConnectorDefinition::CAPABILITIES as $capability) {
            if ($definition->supports($capability)) {
                $switches[] = Toggle::make("{$capability}_enabled")->label(ucfirst($capability));
            }
        }

        if ($definition->appReview) {
            $switches[] = Select::make('review_status')
                ->label('App review status')
                ->options(collect(ConnectorReviewStatus::cases())
                    ->mapWithKeys(fn (ConnectorReviewStatus $status): array => [$status->value => $status->label()])
                    ->all())
                ->native(false)
                ->required();
            $switches[] = Textarea::make('review_notes')->label('App review notes')->rows(2)->maxLength(2000);
        }

        $switches[] = TextInput::make('api_version')
            ->label('API version')
            ->maxLength(50)
            ->helperText('Optional. Pins the platform API version, for example a Graph API version.');

        return [
            Section::make('App credentials')
                ->description($definition->note)
                ->statePath('credentials')
                ->schema($definition->credentialFields === []
                    ? [TextEntry::make('none')->hiddenLabel()->state('This platform needs no developer app.')]
                    : FieldForm::components($definition->credentialFields, $stored, $app->credentials_hint ?? [])),
            Section::make('Setup')
                ->description('Values for the platform\'s developer console. Scopes are requested automatically.')
                ->schema($setup)
                ->visible($setup !== []),
            Section::make('Switches')
                ->schema($switches),
        ];
    }

    private function definition(string $platform): ConnectorDefinition
    {
        return app(ConnectorCatalog::class)->get($platform) ?? abort(404);
    }

    private function admin(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            ConnectorApps::STATUS_ENABLED => 'Enabled',
            ConnectorApps::STATUS_CONFIGURED => 'Configured',
            default => 'Not configured',
        };
    }

    private static function statusColor(string $status): string
    {
        return match ($status) {
            ConnectorApps::STATUS_ENABLED => 'success',
            ConnectorApps::STATUS_CONFIGURED => 'info',
            default => 'gray',
        };
    }
}
