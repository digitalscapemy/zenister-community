<?php

namespace App\Filament\Pages;

use App\Mcp\Admin\AdminConnections;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * Where a superadmin connects ChatGPT or Claude to the admin MCP server
 * (`/mcp/admin`, App\Mcp\Admin), and sees and revokes the apps they
 * connected to it.
 */
class AdminMcp extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.admin-mcp';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?string $navigationLabel = 'AI agent (MCP)';

    protected static ?string $title = 'AI agent (MCP)';

    protected static ?string $slug = 'ai-agent';

    protected static ?int $navigationSort = 20;

    protected ?string $subheading = 'Run Zenister from ChatGPT or Claude. A connected app acts as you, a superadmin: it sees and changes every account, workspace, plan, coupon, connector and blog post.';

    /**
     * A second gate, on top of the panel's own.
     */
    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->canAccessAdmin();
    }

    public function serverUrl(): string
    {
        return url('/mcp/admin');
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Connected apps')
            ->description('Apps you allowed to use the admin server. Revoking one cuts it off at its next request.')
            ->records(fn (): Collection => collect(app(AdminConnections::class)->for($this->admin()))
                ->keyBy('client_id'))
            ->columns([
                TextColumn::make('app')->label('App')->weight('medium'),
                TextColumn::make('connected_at')->label('Connected')->dateTime(),
                TextColumn::make('last_renewed_at')->label('Last renewed')->since(),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label('Revoke')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record): string => "Revoke {$record['app']}?")
                    ->modalDescription('Its tokens stop working at once. To use it again, connect it again.')
                    ->action(function (array $record): void {
                        app(AdminConnections::class)->revoke($this->admin(), (string) $record['client_id']);
                        $this->flushCachedTableRecords();

                        Notification::make()->success()->title("{$record['app']} revoked")->send();
                    }),
            ])
            ->emptyStateHeading('No app connected yet')
            ->emptyStateDescription('Follow the steps above in ChatGPT or Claude.')
            ->paginated(false);
    }

    private function admin(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
