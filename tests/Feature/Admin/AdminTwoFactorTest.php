<?php

use App\Enums\UserStatus;
use App\Filament\Pages\Integrations;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use App\Support\AdminTwoFactor;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;

dataset('admin paths', [
    'dashboard' => ['/admin'],
    'users' => ['/admin/users'],
    'plans' => ['/admin/plans'],
    'connectors' => ['/admin/connectors'],
    'integrations' => ['/admin/integrations'],
    'audit log' => ['/admin/audit-log'],
]);

it('sends a superadmin without two-factor to the security settings', function (string $path) {
    $this->actingAs(superadmin(twoFactor: false))
        ->get($path)
        ->assertRedirect(route('security.edit'));
})->with('admin paths');

it('opens for a superadmin with confirmed two-factor', function (string $path) {
    $this->actingAs(superadmin())->get($path)->assertOk();
})->with('admin paths');

it('does not count two-factor that was started but never confirmed', function () {
    $admin = superadmin(twoFactor: false);
    $admin->forceFill([
        'two_factor_secret' => encrypt('secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-1'])),
        'two_factor_confirmed_at' => null,
    ])->save();

    $this->actingAs($admin)->get('/admin')->assertRedirect(route('security.edit'));
});

it('opens for a superadmin who signed in with a passkey instead', function () {
    $admin = superadmin(twoFactor: false);
    $admin->passkeys()->forceCreate([
        'user_id' => $admin->id,
        'name' => 'Laptop',
        'credential_id' => 'credential-1',
        'credential' => [],
    ]);

    $this->actingAs($admin)
        ->withSession([AdminTwoFactor::PASSKEY_SESSION => true])
        ->get('/admin')
        ->assertOk();
});

it('stays shut for a superadmin who has a passkey but signed in with the password alone', function () {
    $admin = superadmin(twoFactor: false);
    $admin->passkeys()->forceCreate([
        'user_id' => $admin->id,
        'name' => 'Laptop',
        'credential_id' => 'credential-1',
        'credential' => [],
    ]);

    $this->actingAs($admin)->get('/admin')->assertRedirect(route('security.edit'));
});

it('refuses Livewire calls from a superadmin without two-factor', function () {
    $this->actingAs(superadmin(twoFactor: false));

    Livewire::test(ListUsers::class)->assertForbidden();
    Livewire::test(Integrations::class)->assertForbidden();
});

it('still forbids everyone who is not a superadmin', function () {
    $this->actingAs(User::factory()->withTwoFactor()->create())->get('/admin')->assertForbidden();
});

it('forbids a suspended superadmin instead of sending them to settings', function () {
    $admin = superadmin(twoFactor: false);
    $admin->forceFill(['status' => UserStatus::Suspended])->save();

    $this->actingAs($admin)->get('/admin')->assertForbidden();
});

it('tells the superadmin on the security page why they were sent there', function () {
    $this->actingAs(superadmin(twoFactor: false))
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('adminTwoFactorRequired', true));
});

it('shows no admin notice to a superadmin with two-factor, or to anyone else', function (User $user) {
    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('adminTwoFactorRequired', false));
})->with([
    'superadmin with two-factor' => [fn () => superadmin()],
    'ordinary user' => [fn () => User::factory()->create()],
]);

it('can only be switched off on a local machine that asks for it', function (string $environment, bool $flag, bool $required) {
    app()->detectEnvironment(fn () => $environment);
    config(['admin.require_two_factor' => $flag]);

    expect(AdminTwoFactor::required())->toBe($required);

    $response = $this->actingAs(superadmin(twoFactor: false))->get('/admin');

    $required
        ? $response->assertRedirect(route('security.edit'))
        : $response->assertOk();
})->with([
    'local, flag off' => ['local', false, false],
    'local, flag on' => ['local', true, true],
    'production, flag off' => ['production', false, true],
    'production, flag on' => ['production', true, true],
    'staging, flag off' => ['staging', false, true],
    'testing, flag off' => ['testing', false, true],
]);

it('requires two-factor when ADMIN_REQUIRE_2FA is not set at all', function () {
    $previous = getenv('ADMIN_REQUIRE_2FA');
    putenv('ADMIN_REQUIRE_2FA');
    unset($_ENV['ADMIN_REQUIRE_2FA'], $_SERVER['ADMIN_REQUIRE_2FA']);

    try {
        expect((require config_path('admin.php'))['require_two_factor'])->toBeTrue();
    } finally {
        if ($previous !== false) {
            putenv("ADMIN_REQUIRE_2FA={$previous}");
            $_ENV['ADMIN_REQUIRE_2FA'] = $_SERVER['ADMIN_REQUIRE_2FA'] = $previous;
        }
    }
});
