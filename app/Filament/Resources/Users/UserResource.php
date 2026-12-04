<?php

namespace App\Filament\Resources\Users;

use App\Enums\AdminRole;
use App\Enums\TeamRole;
use App\Enums\UserStatus;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Support\AuthorizesAsSuperadmin;
use App\Models\User;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class UserResource extends Resource
{
    use AuthorizesAsSuperadmin;

    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Customers';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Profile')
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('email')
                            ->email()
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->dehydrateStateUsing(fn (?string $state): string => mb_strtolower(trim((string) $state)))
                            ->helperText('Changing the address here does not send a verification email.'),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Profile')
                    ->columnSpanFull()
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('email')->copyable(),
                        TextEntry::make('id')->label('User ID'),
                        TextEntry::make('account_status')
                            ->label('Status')
                            ->state(fn (User $record): string => self::statusLabel($record))
                            ->badge()
                            ->color(fn (string $state): string => self::statusColor($state)),
                        TextEntry::make('status_reason')
                            ->label('Suspension reason')
                            ->placeholder('None')
                            ->visible(fn (User $record): bool => $record->isSuspended()),
                        TextEntry::make('email_verified_at')
                            ->label('Email verified')
                            ->dateTime()
                            ->placeholder('Not verified'),
                        IconEntry::make('two_factor')
                            ->label('Two-factor authentication')
                            ->state(fn (User $record): bool => $record->two_factor_confirmed_at !== null)
                            ->boolean(),
                        IconEntry::make('superadmin')
                            ->label('Superadmin')
                            ->state(fn (User $record): bool => $record->isSuperadmin())
                            ->boolean(),
                        TextEntry::make('created_at')
                            ->label('Registered')
                            ->dateTime(),
                    ]),
                Section::make('Workspaces')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('teamMemberships')
                            ->hiddenLabel()
                            ->table([
                                TableColumn::make('Workspace'),
                                TableColumn::make('Role'),
                                TableColumn::make('Joined'),
                            ])
                            ->schema([
                                TextEntry::make('team.name')->placeholder('Deleted workspace'),
                                TextEntry::make('role')
                                    ->formatStateUsing(fn (mixed $state): string => $state instanceof TeamRole ? $state->label() : (string) $state)
                                    ->badge()
                                    ->color('gray'),
                                TextEntry::make('created_at')->date(),
                            ])
                            ->placeholder('Not a member of any workspace.'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                TextColumn::make('account_status')
                    ->label('Status')
                    ->state(fn (User $record): string => self::statusLabel($record))
                    ->badge()
                    ->color(fn (string $state): string => self::statusColor($state)),
                IconColumn::make('superadmin')
                    ->label('Superadmin')
                    ->state(fn (User $record): bool => $record->isSuperadmin())
                    ->boolean(),
                IconColumn::make('two_factor')
                    ->label('2FA')
                    ->state(fn (User $record): bool => $record->two_factor_confirmed_at !== null)
                    ->boolean(),
                TextColumn::make('teams_count')
                    ->label('Workspaces')
                    ->counts('teams')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Registered')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(UserStatus::cases())
                        ->mapWithKeys(fn (UserStatus $status): array => [$status->value => $status->label()])
                        ->all()),
                TernaryFilter::make('email_verified_at')
                    ->label('Email verified')
                    ->nullable(),
                TernaryFilter::make('superadmin')
                    ->label('Superadmin')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->where('admin_role', AdminRole::Superadmin->value),
                        false: fn (Builder $query): Builder => $query->where(fn (Builder $query): Builder => $query
                            ->whereNull('admin_role')
                            ->orWhere('admin_role', '!=', AdminRole::Superadmin->value)),
                    ),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                ActionGroup::make(UserActions::all()),
            ]);
    }

    /**
     * No create: people register themselves. No delete: removing an account
     * follows the data-deletion flow, which is not built yet.
     */
    protected static function abilities(?Model $record): array
    {
        return ['viewAny', 'view', 'update'];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'view' => ViewUser::route('/{record}'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }

    public static function statusLabel(User $user): string
    {
        return match (true) {
            $user->isSuspended() => 'Suspended',
            $user->email_verified_at === null => 'Unverified',
            default => 'Active',
        };
    }

    public static function statusColor(string $label): string
    {
        return match ($label) {
            'Suspended' => 'danger',
            'Unverified' => 'warning',
            default => 'success',
        };
    }
}
