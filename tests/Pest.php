<?php

use App\Enums\AdminRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Postgres\UsesPostgres;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Pest
|--------------------------------------------------------------------------
|
| New tests are written in Pest. The older PHPUnit class tests in this
| directory are not converted: Pest runs them as they are.
|
| Every Pest test under tests/Feature gets the app (Tests\TestCase) and a
| fresh in-memory database. This does not touch the class tests, which
| choose their own base class and traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

// The hosted edition's tests (cloud/tests), when it is installed.
if (is_dir(__DIR__.'/../cloud/tests')) {
    pest()->extend(TestCase::class)
        ->use(RefreshDatabase::class)
        ->in('../cloud/tests');
}

pest()->extend(TestCase::class)->in('Unit');

// What only Postgres does (the claim with FOR UPDATE SKIP LOCKED). These run
// against the dev stack's Postgres, or the service in CI, on a throwaway
// database of their own, and are skipped when Postgres cannot be reached.
// See Tests\Postgres\UsesPostgres. On their own: `php artisan test --group=postgres`.
pest()->extend(TestCase::class)
    ->use(UsesPostgres::class)
    ->group('postgres')
    ->in('Postgres');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * A superadmin. With two-factor authentication on, as /admin requires,
 * unless asked otherwise.
 */
function superadmin(bool $twoFactor = true): User
{
    $factory = $twoFactor ? User::factory()->withTwoFactor() : User::factory();

    $user = $factory->create();
    $user->forceFill(['admin_role' => AdminRole::Superadmin])->save();

    return $user;
}

/**
 * The newest audit entry for an action, or null when there is none.
 */
function auditEntry(string $action): ?AuditLog
{
    return AuditLog::query()->where('action', $action)->latest('created_at')->latest('id')->first();
}
