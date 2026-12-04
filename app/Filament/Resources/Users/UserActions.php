<?php

namespace App\Filament\Resources\Users;

use App\Actions\Admin\ResetUserTwoFactor;
use App\Actions\Admin\SendUserPasswordReset;
use App\Actions\Admin\SetSuperadmin;
use App\Actions\Admin\SignOutUser;
use App\Actions\Admin\SuspendUser;
use App\Actions\Admin\VerifyUserEmail;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Password;

/**
 * Things an admin can do to an account. Used in the users table and on the
 * user page, so both always offer the same actions. Each one runs an
 * App\Actions\Admin class, which also writes the audit entry.
 */
class UserActions
{
    /**
     * @return list<Action>
     */
    public static function all(): array
    {
        return [
            self::verifyEmail(),
            self::sendPasswordReset(),
            self::signOutEverywhere(),
            self::resetTwoFactor(),
            self::suspend(),
            self::unsuspend(),
            self::makeSuperadmin(),
            self::removeSuperadmin(),
        ];
    }

    public static function verifyEmail(): Action
    {
        return Action::make('verifyEmail')
            ->label('Mark email as verified')
            ->icon(Heroicon::OutlinedCheckBadge)
            ->visible(fn (User $record): bool => $record->email_verified_at === null)
            ->requiresConfirmation()
            ->modalDescription('The account is treated as verified without the person clicking the link in their email.')
            ->action(function (User $record): void {
                app(VerifyUserEmail::class)->handle($record, self::admin());

                Notification::make()->success()->title('Email marked as verified')->send();
            });
    }

    public static function sendPasswordReset(): Action
    {
        return Action::make('sendPasswordReset')
            ->label('Send password reset')
            ->icon(Heroicon::OutlinedEnvelope)
            ->visible(fn (User $record): bool => ! $record->isSuspended())
            ->requiresConfirmation()
            ->modalHeading(fn (User $record): string => "Send a password reset link to {$record->email}?")
            ->modalDescription('They get the same email as from "Forgot password". Their current password keeps working until they choose a new one.')
            ->modalSubmitActionLabel('Send link')
            ->action(function (User $record): void {
                $status = app(SendUserPasswordReset::class)->handle($record, self::admin());

                match ($status) {
                    Password::RESET_LINK_SENT => Notification::make()->success()->title('Password reset link sent')->send(),
                    Password::RESET_THROTTLED => Notification::make()->warning()->title('A link was sent moments ago')->body('Wait a minute before sending another one.')->send(),
                    default => Notification::make()->danger()->title('The link could not be sent')->send(),
                };
            });
    }

    public static function signOutEverywhere(): Action
    {
        return Action::make('signOutEverywhere')
            ->label('Sign out everywhere')
            ->icon(Heroicon::OutlinedArrowRightStartOnRectangle)
            ->requiresConfirmation()
            ->modalHeading(fn (User $record): string => "Sign {$record->email} out everywhere?")
            ->modalDescription(fn (User $record): string => $record->is(self::admin())
                ? 'Every session of your own account ends, including this one. You will have to log in again.'
                : 'Every session on every device ends and "remember me" stops working. They can log in again right away.')
            ->modalSubmitActionLabel('Sign out')
            ->action(function (User $record): void {
                app(SignOutUser::class)->handle($record, self::admin());

                Notification::make()->success()->title('Signed out everywhere')->send();
            });
    }

    public static function resetTwoFactor(): Action
    {
        return Action::make('resetTwoFactor')
            ->label('Reset two-factor')
            ->icon(Heroicon::OutlinedDevicePhoneMobile)
            ->color('danger')
            ->visible(fn (User $record): bool => $record->two_factor_secret !== null)
            ->requiresConfirmation()
            ->modalHeading(fn (User $record): string => "Reset two-factor authentication for {$record->email}?")
            ->modalDescription(fn (User $record): string => $record->isSuperadmin()
                ? 'Their authenticator app and recovery codes stop working. As a superadmin they cannot open this admin panel until they turn two-factor on again.'
                : 'Their authenticator app and recovery codes stop working, and they log in with their password alone until they turn it on again. Only do this after checking who is asking.')
            ->modalSubmitActionLabel('Reset two-factor')
            ->action(function (User $record): void {
                app(ResetUserTwoFactor::class)->handle($record, self::admin());

                Notification::make()->success()->title('Two-factor authentication reset')->send();
            });
    }

    public static function suspend(): Action
    {
        return Action::make('suspend')
            ->label('Suspend')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->visible(fn (User $record): bool => ! $record->isSuspended() && ! $record->is(self::admin()))
            ->modalHeading(fn (User $record): string => "Suspend {$record->email}?")
            ->modalDescription('They are signed out everywhere and cannot sign in until the suspension is lifted. Their workspaces and scheduled posts are not touched.')
            ->modalSubmitActionLabel('Suspend')
            ->schema([
                Textarea::make('reason')
                    ->label('Reason')
                    ->helperText('Internal note. Not shown to the person.')
                    ->rows(3)
                    ->maxLength(1000),
            ])
            ->action(function (User $record, array $data): void {
                app(SuspendUser::class)->handle($record, $data['reason'] ?? null, self::admin());

                Notification::make()->success()->title('Account suspended')->send();
            });
    }

    public static function unsuspend(): Action
    {
        return Action::make('unsuspend')
            ->label('Lift suspension')
            ->icon(Heroicon::OutlinedLockOpen)
            ->visible(fn (User $record): bool => $record->isSuspended())
            ->requiresConfirmation()
            ->action(function (User $record): void {
                app(SuspendUser::class)->unsuspend($record, self::admin());

                Notification::make()->success()->title('Suspension lifted')->send();
            });
    }

    public static function makeSuperadmin(): Action
    {
        return Action::make('makeSuperadmin')
            ->label('Make superadmin')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->visible(fn (User $record): bool => ! $record->isSuperadmin())
            ->requiresConfirmation()
            ->modalHeading(fn (User $record): string => "Make {$record->email} a superadmin?")
            ->modalDescription('They get full access to this admin panel: every user, workspace, plan and integration key. The panel only opens for them once they have two-factor authentication on.')
            ->action(function (User $record): void {
                app(SetSuperadmin::class)->handle($record, true, self::admin());

                Notification::make()->success()->title('Superadmin access granted')->send();
            });
    }

    public static function removeSuperadmin(): Action
    {
        return Action::make('removeSuperadmin')
            ->label('Remove superadmin')
            ->icon(Heroicon::OutlinedShieldExclamation)
            ->color('danger')
            // You cannot lock yourself out.
            ->visible(fn (User $record): bool => $record->isSuperadmin() && ! $record->is(self::admin()))
            ->requiresConfirmation()
            ->action(function (User $record): void {
                app(SetSuperadmin::class)->handle($record, false, self::admin());

                Notification::make()->success()->title('Superadmin access removed')->send();
            });
    }

    private static function admin(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
