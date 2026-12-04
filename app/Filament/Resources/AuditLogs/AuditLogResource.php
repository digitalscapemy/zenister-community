<?php

namespace App\Filament\Resources\AuditLogs;

use App\Audit\AuditActor;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Support\AuthorizesAsSuperadmin;
use App\Models\AuditLog;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * The audit log, read-only: what superadmins did in this panel, what people
 * did to their workspaces, and sign-in and account-security events.
 * Entries are written with App\Audit\Audit.
 */
class AuditLogResource extends Resource
{
    use AuthorizesAsSuperadmin;

    protected static ?string $model = AuditLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Audit log';

    protected static ?string $slug = 'audit-log';

    protected static ?string $modelLabel = 'audit entry';

    protected static ?string $pluralModelLabel = 'audit log';

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columns(2)
                    ->schema([
                        TextEntry::make('created_at')
                            ->label('When')
                            ->dateTime('Y-m-d H:i:s T'),
                        TextEntry::make('action')
                            ->fontFamily(FontFamily::Mono)
                            ->copyable(),
                        TextEntry::make('actor_label')
                            ->label('Actor')
                            ->state(fn (AuditLog $record): string => self::actorLabel($record)),
                        TextEntry::make('actor_type')
                            ->label('Acting as')
                            ->formatStateUsing(fn (AuditActor $state): string => $state->label())
                            ->badge()
                            ->color(fn (AuditActor $state): string => self::actorColor($state)),
                        TextEntry::make('subject')
                            ->state(fn (AuditLog $record): ?string => $record->subject_type === null
                                ? null
                                : "{$record->subject_type} #{$record->subject_id}")
                            ->placeholder('None'),
                        TextEntry::make('team.name')
                            ->label('Workspace')
                            ->placeholder('Platform'),
                        TextEntry::make('summary')
                            ->placeholder('None')
                            ->columnSpanFull(),
                        TextEntry::make('changes_json')
                            ->label('Details')
                            ->state(fn (AuditLog $record): ?string => $record->changes === null
                                ? null
                                : (string) json_encode($record->changes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                            ->fontFamily(FontFamily::Mono)
                            ->extraAttributes(['style' => 'white-space: pre-wrap; word-break: break-word;'])
                            ->placeholder('None')
                            ->columnSpanFull(),
                        TextEntry::make('ip')
                            ->label('IP address')
                            ->placeholder('Unknown')
                            ->copyable(),
                        TextEntry::make('request_id')
                            ->label('Request ID')
                            ->placeholder('None'),
                        TextEntry::make('user_agent')
                            ->label('Browser')
                            ->placeholder('Unknown')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['actor', 'team']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('When')
                    ->dateTime('Y-m-d H:i:s')
                    ->sortable(),
                TextColumn::make('actor_label')
                    ->label('Actor')
                    ->state(fn (AuditLog $record): string => self::actorLabel($record))
                    ->description(fn (AuditLog $record): string => $record->actor_type->label()),
                TextColumn::make('action')
                    ->fontFamily(FontFamily::Mono)
                    ->searchable(),
                TextColumn::make('summary')
                    ->wrap()
                    ->searchable()
                    ->placeholder('None'),
                TextColumn::make('team.name')
                    ->label('Workspace')
                    ->placeholder('Platform'),
                TextColumn::make('ip')
                    ->label('IP address')
                    ->placeholder('Unknown')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('actor_id')
                    ->label('Actor')
                    ->relationship('actor', 'email')
                    ->searchable(),
                SelectFilter::make('actor_type')
                    ->label('Acting as')
                    ->options(collect(AuditActor::cases())
                        ->mapWithKeys(fn (AuditActor $actor): array => [$actor->value => $actor->label()])
                        ->all()),
                SelectFilter::make('action')
                    ->options(fn (): array => AuditLog::query()
                        ->select('action')
                        ->distinct()
                        ->orderBy('action')
                        ->pluck('action', 'action')
                        ->all())
                    ->searchable(),
                SelectFilter::make('team_id')
                    ->label('Workspace')
                    ->relationship('team', 'name')
                    ->searchable(),
                Filter::make('created_at')
                    ->schema([
                        DatePicker::make('from')->label('From')->native(false),
                        DatePicker::make('until')->label('Until')->native(false),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, mixed $date): Builder => $query
                            ->where('created_at', '>=', Carbon::parse((string) $date)->startOfDay()))
                        ->when($data['until'] ?? null, fn (Builder $query, mixed $date): Builder => $query
                            ->where('created_at', '<=', Carbon::parse((string) $date)->endOfDay())))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['from'] ?? null)) {
                            $indicators['from'] = 'From '.Carbon::parse((string) $data['from'])->toFormattedDateString();
                        }

                        if (filled($data['until'] ?? null)) {
                            $indicators['until'] = 'Until '.Carbon::parse((string) $data['until'])->toFormattedDateString();
                        }

                        return $indicators;
                    }),
            ])
            ->recordActions([
                ViewAction::make()
                    ->modalHeading('Audit entry')
                    ->modalWidth(Width::ThreeExtraLarge),
            ]);
    }

    /**
     * Read-only: entries are written by the app and never edited or removed.
     */
    protected static function abilities(?Model $record): array
    {
        return ['viewAny', 'view'];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAuditLogs::route('/'),
        ];
    }

    public static function actorLabel(AuditLog $entry): string
    {
        $member = match (true) {
            $entry->actor !== null => $entry->actor->email,
            $entry->actor_id !== null => "Deleted user #{$entry->actor_id}",
            default => null,
        };

        // A key, a connected app or a flow: named first, then the member it acts as.
        if ($entry->actor_type->isDelegated()) {
            $via = $entry->via_name ?? $entry->via_id ?? $entry->actor_type->label();

            return $member === null ? $via : "{$via} (as {$member})";
        }

        return $member ?? 'System';
    }

    private static function actorColor(AuditActor $actor): string
    {
        return match ($actor) {
            AuditActor::Admin => 'warning',
            AuditActor::User => 'info',
            AuditActor::System => 'gray',
            AuditActor::ApiKey, AuditActor::McpClient, AuditActor::Flow => 'success',
        };
    }
}
