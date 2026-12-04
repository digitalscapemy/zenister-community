<?php

use Tests\Postgres\PostgresTestDatabase;

/*
| The Postgres tests wipe their database. This is the rule that keeps them
| away from every other one (a wrongly configured test run once emptied the
| development database).
*/

it('refuses every database whose name does not end in _testing', function (string $name) {
    expect(fn () => PostgresTestDatabase::assertSafe($name))->toThrow(RuntimeException::class, 'refuse to run');
})->with([
    'the development database' => ['zenister'],
    'production-like' => ['zenister_production'],
    'ends in test, not testing' => ['zenister_test'],
    'testing in the middle' => ['zenister_testing_copy'],
    'only the suffix' => ['_testing'],
    'empty' => [''],
    'an attempt to write SQL' => ['x"; drop database zenister; --_testing'],
    'upper case' => ['Zenister_testing'],
]);

it('accepts a throwaway test database', function (string $name) {
    expect(PostgresTestDatabase::assertSafe($name))->toBe($name);
})->with(['zenister_testing', 'zenister_p3_testing', 'ci_testing']);

it('never takes the name from DB_DATABASE, and refuses to build a connection for an unsafe one', function () {
    config(['database.connections.pgsql.database' => 'zenister']);

    $config = PostgresTestDatabase::config((array) config('database.connections.pgsql'), PostgresTestDatabase::name());

    expect($config['database'])->toEndWith('_testing')
        ->and($config['driver'])->toBe('pgsql')
        ->and(fn () => PostgresTestDatabase::config((array) config('database.connections.pgsql'), 'zenister'))->toThrow(RuntimeException::class);
});
