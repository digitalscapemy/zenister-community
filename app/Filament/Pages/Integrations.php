<?php

namespace App\Filament\Pages;

use App\Actions\Admin\SaveIntegrationSettings;
use App\Filament\Support\FieldForm;
use App\Models\User;
use App\Settings\Field;
use App\Settings\Integration;
use App\Settings\IntegrationCatalog;
use App\Settings\SystemSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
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
use Illuminate\Mail\Message;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Message as MimeMessage;
use Throwable;
use UnitEnum;

/**
 * System services configured from /admin: sign-in providers, mail, billing
 * gateways, storage, bot check, error reporting and analytics. The rows and
 * the form come from IntegrationCatalog.
 */
class Integrations extends Page implements HasTable
{
    use InteractsWithTable;

    public const STATUS_NOT_CONFIGURED = 'not_configured';

    public const STATUS_CONFIGURED = 'configured';

    public const STATUS_ENABLED = 'enabled';

    protected string $view = 'filament.pages.integrations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 10;

    protected ?string $subheading = 'Keys saved here are encrypted and win over the .env file. Secrets are never shown again.';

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
                    ->label('Integration')
                    ->weight('medium')
                    ->description(fn (array $record): string => $record['description'])
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        self::STATUS_ENABLED => 'Enabled',
                        self::STATUS_CONFIGURED => 'Configured',
                        default => 'Not configured',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        self::STATUS_ENABLED => 'success',
                        self::STATUS_CONFIGURED => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('source')
                    ->label('Values from')
                    ->placeholder('Nothing set'),
            ])
            ->recordActions([
                $this->configureRow(),
                $this->sendTestEmail(),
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
            ->modalDescription(fn (array $record): string => $record['description'])
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (array $record): array => $this->formState($this->integration($record['group'])))
            ->schema(fn (array $record): array => $this->formSchema($this->integration($record['group'])))
            ->action(function (array $data, array $record): void {
                app(SaveIntegrationSettings::class)->handle($this->integration($record['group']), $data, $this->admin());

                // The rows were read before the save; read them again.
                $this->flushCachedTableRecords();

                Notification::make()->success()->title("{$record['name']} saved")->send();
            });
    }

    /**
     * Sendscape only: send one email through the Sendscape mailer with the
     * saved settings, even while "Send all mail through Sendscape" is off,
     * and show what Sendscape answered.
     */
    private function sendTestEmail(): Action
    {
        return Action::make('sendTestEmail')
            ->label('Send test email')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->visible(fn (array $record): bool => $record['group'] === 'mail.sendscape' && $record['status'] !== self::STATUS_NOT_CONFIGURED)
            ->modalHeading('Send a test email through Sendscape')
            ->modalDescription('Uses the settings saved here. Save any changes first.')
            ->modalSubmitActionLabel('Send')
            ->fillForm(fn (): array => ['to' => $this->admin()?->email])
            ->schema([
                TextInput::make('to')->label('Send to')->email()->required(),
            ])
            ->action(function (array $data): void {
                $from = (string) config('mail.from.address');

                try {
                    $sent = Mail::mailer('sendscape')->raw(
                        "This is a test email from Zenister, sent through Sendscape.\n\nSent at ".now()->toDateTimeString().' ('.config('app.timezone').') from '.config('app.url').'.',
                        fn (Message $message) => $message->to($data['to'])->subject('Zenister test email'),
                    );
                } catch (Throwable $e) {
                    Notification::make()->danger()->title('Sendscape did not send the email')
                        ->body(Str::limit($e->getMessage(), 400))->persistent()->send();

                    return;
                }

                $original = $sent?->getOriginalMessage();
                $id = $original instanceof MimeMessage ? $original->getHeaders()->get('X-Sendscape-Email-ID')?->getBodyAsString() : null;

                Notification::make()->success()->title("Test email sent to {$data['to']}")
                    ->body('From '.$from.($id ? ". Sendscape email ID: {$id}" : '').'. Delivery is checked by Sendscape afterwards; look in the inbox (and spam).')
                    ->send();
            });
    }

    private function clearRow(): Action
    {
        return Action::make('clear')
            ->label('Clear')
            ->icon(Heroicon::OutlinedTrash)
            ->iconButton()
            ->tooltip('Clear saved settings')
            ->color('danger')
            ->visible(fn (array $record): bool => $record['has_stored'])
            ->requiresConfirmation()
            ->modalHeading(fn (array $record): string => "Clear {$record['name']} settings?")
            ->modalDescription('Everything saved here for this integration is removed. Values from the .env file, if any, take over again.')
            ->action(function (array $record): void {
                app(SaveIntegrationSettings::class)->clear($this->integration($record['group']), $this->admin());
                $this->flushCachedTableRecords();

                Notification::make()->success()->title("{$record['name']} cleared")->send();
            });
    }

    /**
     * @return Collection<string, mixed>
     */
    private function records(?string $search): Collection
    {
        $settings = app(SystemSettings::class);

        return collect(app(IntegrationCatalog::class)->all())
            ->filter(fn (Integration $integration): bool => blank($search)
                || Str::contains($integration->name, $search, ignoreCase: true))
            ->mapWithKeys(function (Integration $integration) use ($settings): array {
                $hasStored = collect($integration->fields)
                    ->contains(fn (Field $field): bool => $settings->has($integration->key($field->name)));

                $status = self::status($integration);

                // Dots in a record key would be read as nesting by Livewire.
                return [str_replace('.', '-', $integration->group) => [
                    'group' => $integration->group,
                    'name' => $integration->name,
                    'description' => $integration->description,
                    'status' => $status,
                    'source' => match (true) {
                        $hasStored => 'Admin panel',
                        $status !== self::STATUS_NOT_CONFIGURED => 'Environment (.env)',
                        default => null,
                    },
                    'has_stored' => $hasStored,
                ]];
            });
    }

    /**
     * Whether the integration has what it needs, counting both values saved
     * here and values from .env.
     */
    public static function status(Integration $integration): string
    {
        foreach ($integration->fields as $field) {
            if ($field->required && blank(self::effective($integration, $field))) {
                return self::STATUS_NOT_CONFIGURED;
            }
        }

        $toggle = $integration->toggle();

        if ($toggle === null) {
            return self::STATUS_CONFIGURED;
        }

        return self::effective($integration, $toggle) ? self::STATUS_ENABLED : self::STATUS_CONFIGURED;
    }

    /**
     * The value in force for a field: the one saved here, else the one
     * config got from .env.
     */
    private static function effective(Integration $integration, Field $field): mixed
    {
        $settings = app(SystemSettings::class);
        $key = $integration->key($field->name);

        if ($settings->has($key)) {
            return $settings->get($key);
        }

        if ($field->config === null) {
            return null;
        }

        $value = config($field->config);

        if ($field->configMap === null) {
            return $value;
        }

        // Mapped fields (a switch that sets a config string): on when
        // config already holds the mapped value.
        return in_array($value, $field->configMap, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function formState(Integration $integration): array
    {
        $settings = app(SystemSettings::class);
        $values = [];

        foreach ($integration->fields as $field) {
            // Secrets are left out: they are never sent back to the browser.
            if ($field->isSecret()) {
                continue;
            }

            $values[$field->name] = $settings->get($integration->key($field->name));
        }

        return FieldForm::fillable($integration->fields, $values);
    }

    /**
     * @return list<Component>
     */
    private function formSchema(Integration $integration): array
    {
        $settings = app(SystemSettings::class);
        $stored = [];
        $hints = [];

        foreach ($integration->fields as $field) {
            $stored[$field->name] = $settings->has($integration->key($field->name));
            $hints[$field->name] = $settings->hint($integration->key($field->name));
        }

        $setup = [];

        foreach ($integration->urls as $label => $path) {
            $setup[] = FieldForm::copyable('url_'.Str::slug($label, '_'), $label, url($path));
        }

        if ($integration->consoleUrl !== null) {
            $setup[] = TextEntry::make('console_url')
                ->label('Where to get these')
                ->state($integration->consoleUrl)
                ->url($integration->consoleUrl, shouldOpenInNewTab: true)
                ->color('primary');
        }

        return [
            Section::make('Settings')
                ->description($integration->note)
                ->schema(FieldForm::components($integration->fields, $stored, $hints)),
            Section::make('Setup')
                ->description('Values to paste into the service\'s own settings.')
                ->schema($setup)
                ->visible($setup !== []),
        ];
    }

    private function integration(string $group): Integration
    {
        return app(IntegrationCatalog::class)->get($group) ?? abort(404);
    }

    private function admin(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
