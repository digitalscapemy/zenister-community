<?php

namespace Tests\Postgres;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Where the Postgres tests run, and the rule that keeps them away from
 * every other database.
 *
 * These tests wipe their database (`migrate:fresh`, `TRUNCATE`). A test run
 * that was pointed at the wrong database once emptied the development one
 * (the status notes, "Perangkap"). So the name is decided here and nowhere
 * else, and it is refused unless it ends in `_testing`:
 *
 *   - the name never comes from DB_DATABASE, only from PG_TEST_DATABASE
 *     (default `zenister_testing`);
 *   - `assertSafe()` is called before anything is connected to, and again
 *     with what the server itself says (`select current_database()`) before
 *     anything is wiped.
 *
 * Host, port and login default to the `pgsql` connection of the app (the
 * dev stack's Postgres); PG_TEST_HOST, PG_TEST_PORT, PG_TEST_USERNAME and
 * PG_TEST_PASSWORD override them (CI).
 */
final class PostgresTestDatabase
{
    public const DEFAULT_NAME = 'zenister_testing';

    /** The connection the tests run on: the app's default while a Postgres test runs. */
    public const CONNECTION = 'pgsql_testing';

    /** A second session on the same database: "another worker". */
    public const SECOND_CONNECTION = 'pgsql_testing_b';

    /**
     * The database the Postgres tests use in this process.
     *
     * @throws RuntimeException when the name does not end in `_testing`.
     */
    public static function name(): string
    {
        $name = (string) (self::env('PG_TEST_DATABASE') ?? self::DEFAULT_NAME);

        self::assertSafe($name);

        // `artisan test --parallel`: one database per process, still ending in `_testing`.
        $token = $_SERVER['TEST_TOKEN'] ?? null;

        if (is_string($token) && $token !== '') {
            $name = substr($name, 0, -strlen('_testing')).'_p'.preg_replace('/\W/', '', $token).'_testing';
        }

        return self::assertSafe($name);
    }

    /**
     * Refuse every name that is not plainly a throwaway test database.
     *
     * @throws RuntimeException
     */
    public static function assertSafe(string $name): string
    {
        if (preg_match('/^[a-z][a-z0-9_]*_testing$/', $name) !== 1) {
            throw new RuntimeException(
                "The Postgres tests refuse to run on the database [{$name}]: they wipe their database, so its name must end in `_testing` (lowercase letters, digits and underscores). Set PG_TEST_DATABASE, or leave it unset to use `".self::DEFAULT_NAME.'`.'
            );
        }

        return $name;
    }

    /**
     * A connection config for the test database, built from the app's
     * `pgsql` connection.
     *
     * @param  array<string, mixed>  $base  config('database.connections.pgsql')
     * @return array<string, mixed>
     */
    public static function config(array $base, string $database): array
    {
        return [
            ...$base,
            'driver' => 'pgsql',
            'url' => null,
            'host' => self::env('PG_TEST_HOST') ?? $base['host'] ?? '127.0.0.1',
            'port' => self::env('PG_TEST_PORT') ?? $base['port'] ?? '5432',
            'username' => self::env('PG_TEST_USERNAME') ?? $base['username'] ?? 'zenister',
            'password' => self::env('PG_TEST_PASSWORD') ?? $base['password'] ?? '',
            'database' => self::assertSafe($database),
        ];
    }

    /**
     * Make sure the server answers and the test database exists (it is
     * created when missing). Returns null when all is well, else why not.
     *
     * @param  array<string, mixed>  $config
     */
    public static function prepare(array $config): ?string
    {
        $database = self::assertSafe((string) $config['database']);

        try {
            // Through the maintenance database: the test database may not exist yet.
            $server = new PDO(
                "pgsql:host={$config['host']};port={$config['port']};dbname=postgres;connect_timeout=3",
                (string) $config['username'],
                (string) $config['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
        } catch (PDOException $e) {
            return "Postgres is not reachable at {$config['host']}:{$config['port']} ({$e->getMessage()}).";
        }

        try {
            $exists = $server->prepare('select 1 from pg_database where datname = ?');
            $exists->execute([$database]);

            if ($exists->fetchColumn() === false) {
                // The name was checked against a strict pattern above, so it is safe to write into the statement.
                $server->exec("create database \"{$database}\"");
            }
        } catch (PDOException $e) {
            return "The test database [{$database}] does not exist and could not be created ({$e->getMessage()}). Create it once: createdb {$database}";
        }

        return null;
    }

    /**
     * Whether a missing Postgres fails the run instead of skipping the tests (CI).
     */
    public static function required(): bool
    {
        return filter_var(self::env('PG_TEST_REQUIRED') ?? false, FILTER_VALIDATE_BOOL);
    }

    private static function env(string $key): ?string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
