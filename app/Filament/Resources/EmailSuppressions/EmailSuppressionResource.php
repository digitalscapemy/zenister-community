<?php

namespace App\Filament\Resources\EmailSuppressions;

use App\Audit\Audit;
use App\Enums\EmailSuppressionReason;
use App\Filament\Resources\EmailSuppressions\Pages\ManageEmailSuppressions;
use App\Filament\Support\AuthorizesAsSuperadmin;
use App\Models\EmailSuppression;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Addresses mail is never sent to: hard bounces and complaints reported by
 * Sendscape, plus addresses an admin adds by hand.
 */
class EmailSuppressionResource extends Resource
{
    use AuthorizesAsSuperadmin;

    protected static ?string $model = EmailSuppression::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNoSymbol;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Email suppressions';

    protected static ?string $pluralModelLabel = 'email suppressions';

    protected static ?string $modelLabel = 'suppressed address';

    protected static ?string $recordTitleAttribute = 'email';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('email')
                    ->email()
                    ->required()
                    ->maxLength(255)
                    ->helperText('No mail of any kind is sent to this address while it is on the list.'),
                DateTimePicker::make('expires_at')
                    ->label('Expires')
                    ->helperText('Optional. Leave blank to suppress until removed.')
                    ->native(false)
                    ->seconds(false)
                    ->minDate(now()),
            ])
            ->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('email')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('email')
                    ->searchable()
                    ->copyable(),
                TextColumn::make('reason')
                    ->badge()
                    ->formatStateUsing(fn (EmailSuppressionReason $state): string => self::reasonLabel($state))
                    ->color(fn (EmailSuppressionReason $state): string => match ($state) {
                        EmailSuppressionReason::HardBounce => 'danger',
                        EmailSuppressionReason::Complaint => 'warning',
                        EmailSuppressionReason::Manual => 'gray',
                    }),
                TextColumn::make('source')
                    ->formatStateUsing(fn (string $state): string => ucfirst($state)),
                TextColumn::make('created_at')
                    ->label('Added')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('expires_at')
                    ->label('Expires')
                    ->dateTime()
                    ->placeholder('Never')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('reason')
                    ->options(collect(EmailSuppressionReason::cases())
                        ->mapWithKeys(fn (EmailSuppressionReason $reason): array => [$reason->value => self::reasonLabel($reason)])
                        ->all()),
                SelectFilter::make('source')
                    ->options([
                        EmailSuppression::SOURCE_SENDSCAPE => 'Sendscape',
                        EmailSuppression::SOURCE_ADMIN => 'Admin',
                    ]),
            ])
            ->recordActions([
                DeleteAction::make()
                    ->label('Remove')
                    ->modalHeading('Remove from the suppression list?')
                    ->modalDescription('Mail can be sent to this address again. If it bounced before, it will likely bounce again and be added back.')
                    ->after(fn (EmailSuppression $record) => self::auditRemoval($record)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->label('Remove selected')
                        // Before, while the selected rows can still be read.
                        ->before(fn (Collection $records) => $records->each(
                            fn (Model $record) => $record instanceof EmailSuppression ? self::auditRemoval($record) : null,
                        )),
                ]),
            ]);
    }

    private static function auditRemoval(EmailSuppression $suppression): void
    {
        Audit::admin('admin.email_suppression.removed', $suppression, [
            'email' => $suppression->email,
            'reason' => $suppression->reason->value,
            'source' => $suppression->source,
        ], summary: $suppression->email);
    }

    /**
     * Entries are added or removed, never edited.
     */
    protected static function abilities(?Model $record): array
    {
        return ['viewAny', 'create', 'delete', 'deleteAny'];
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageEmailSuppressions::route('/'),
        ];
    }

    private static function reasonLabel(EmailSuppressionReason $reason): string
    {
        return ucfirst(str_replace('_', ' ', $reason->value));
    }
}
