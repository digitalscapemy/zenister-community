<?php

use App\Enums\SocialProvider;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\Billing\BillingController;
use App\Http\Controllers\Billing\InvoiceController;
use App\Http\Controllers\Settings\ApiKeyController;
use App\Http\Controllers\Settings\DataExportController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\WebhookController;
use App\Http\Controllers\Teams\TeamController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\Teams\TeamMemberController;
use App\Http\Middleware\EnsureTeamMembership;
use App\Http\Middleware\RequirePasswordWhenSet;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->middleware('throttle:20,1')->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // A copy of your data (PDPA): asked for here, built by a queued job, downloaded
    // through a signed address by the person who asked, and nobody else.
    Route::post('settings/data-export', [DataExportController::class, 'store'])->middleware('throttle:6,1')->name('data-export.store');
    Route::get('settings/data-export/{export}/download', [DataExportController::class, 'download'])
        ->middleware(['signed', 'throttle:30,1'])
        ->name('data-export.download');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePasswordWhenSet::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    // Connect starts with a POST so that another site cannot start it for the user.
    Route::middleware(RequirePasswordWhenSet::class)
        ->prefix('settings/connected-accounts/{provider}')
        ->whereIn('provider', array_column(SocialProvider::cases(), 'value'))
        ->group(function () {
            Route::post('/', [SocialAuthController::class, 'link'])->name('social.link');
            Route::delete('/', [SocialAuthController::class, 'unlink'])->name('social.unlink');
        });

    Route::get('settings/workspaces', [TeamController::class, 'index'])->name('teams.index');
    Route::post('settings/workspaces', [TeamController::class, 'store'])->middleware('throttle:10,1')->name('teams.store');

    Route::middleware(EnsureTeamMembership::class)->group(function () {
        Route::get('settings/workspaces/{team}', [TeamController::class, 'edit'])->name('teams.edit');
        Route::patch('settings/workspaces/{team}', [TeamController::class, 'update'])->name('teams.update');
        Route::patch('settings/workspaces/{team}/timezone', [TeamController::class, 'timezone'])->name('teams.timezone');
        Route::delete('settings/workspaces/{team}', [TeamController::class, 'destroy'])->name('teams.destroy');
        Route::post('settings/workspaces/{team}/switch', [TeamController::class, 'switch'])->name('teams.switch');
        Route::delete('settings/workspaces/{team}/leave', [TeamController::class, 'leave'])->name('teams.leave');

        Route::patch('settings/workspaces/{team}/members/{user}', [TeamMemberController::class, 'update'])->name('teams.members.update');
        Route::delete('settings/workspaces/{team}/members/{user}', [TeamMemberController::class, 'destroy'])->name('teams.members.destroy');

        // Sends email to an address the member names.
        Route::post('settings/workspaces/{team}/invitations', [TeamInvitationController::class, 'store'])->middleware('throttle:20,1')->name('teams.invitations.store');
        Route::delete('settings/workspaces/{team}/invitations/{invitation}', [TeamInvitationController::class, 'destroy'])->name('teams.invitations.destroy');

        // API keys of a workspace (docs/API.md section 1.2). Made and revoked here only: a key cannot make a key.
        Route::prefix('settings/workspaces/{team}/api-keys')->name('api-keys.')->group(function () {
            Route::get('/', [ApiKeyController::class, 'index'])->name('index');
            Route::post('/', [ApiKeyController::class, 'store'])->middleware('throttle:20,1')->name('store');
            Route::delete('{apiKey}', [ApiKeyController::class, 'destroy'])->name('destroy');
        });

        // Plan and billing of a workspace. Owners manage it, admins may look
        // (TeamPermission::ViewBilling / ManageBilling, checked in the controller).
        Route::prefix('settings/workspaces/{team}/billing')->name('billing.')->group(function () {
            Route::get('/', [BillingController::class, 'show'])->name('show');
            Route::post('preview', [BillingController::class, 'preview'])->middleware('throttle:120,1')->name('preview');
            Route::post('subscribe', [BillingController::class, 'subscribe'])->middleware('throttle:20,1')->name('subscribe');
            Route::delete('change', [BillingController::class, 'keep'])->middleware('throttle:20,1')->name('keep');
            Route::post('cancel', [BillingController::class, 'cancel'])->middleware('throttle:20,1')->name('cancel');
            Route::post('resume', [BillingController::class, 'resume'])->middleware('throttle:20,1')->name('resume');
            Route::post('coupon', [BillingController::class, 'coupon'])->middleware('throttle:20,1')->name('coupon');
            Route::patch('details', [BillingController::class, 'details'])->middleware('throttle:30,1')->name('details');
            Route::post('payment-method', [BillingController::class, 'paymentMethod'])->middleware('throttle:20,1')->name('payment-method');
            Route::post('pay', [BillingController::class, 'pay'])->middleware('throttle:20,1')->name('pay');
            Route::post('portal', [BillingController::class, 'portal'])->middleware('throttle:20,1')->name('portal');
            // Where a gateway sends people back to after its hosted page.
            Route::get('back/{checkout}', [BillingController::class, 'back'])->name('back');
            Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
        });

        // Outbound webhooks of a workspace: endpoints, their delivery log, test and resend.
        Route::prefix('settings/workspaces/{team}/webhooks')->name('webhooks.')->group(function () {
            Route::get('/', [WebhookController::class, 'index'])->name('index');
            Route::post('/', [WebhookController::class, 'store'])->middleware('throttle:20,1')->name('store');
            Route::patch('{webhook}', [WebhookController::class, 'update'])->middleware('throttle:60,1')->name('update');
            Route::delete('{webhook}', [WebhookController::class, 'destroy'])->name('destroy');
            Route::post('{webhook}/secret', [WebhookController::class, 'rotate'])->middleware('throttle:10,1')->name('rotate');
            Route::post('{webhook}/test', [WebhookController::class, 'test'])->middleware('throttle:20,1')->name('test');
            Route::post('{webhook}/deliveries/{delivery}/resend', [WebhookController::class, 'resend'])->middleware('throttle:30,1')->name('resend');
        });
    });
});

// Any invoice as a printable page, for superadmins (linked from /admin).
Route::get('billing/invoices/{invoice}', [InvoiceController::class, 'admin'])
    ->middleware(['auth', 'verified'])
    ->name('billing.invoices.admin');

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
