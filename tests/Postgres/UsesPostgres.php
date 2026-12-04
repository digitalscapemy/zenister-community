<?php

namespace Tests\Postgres;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Runs a test against a real Postgres instead of the in-memory SQLite the
 * rest of the suite uses: the dev stack's Postgres, or the service in CI.
 * For what only Postgres does, like `FOR UPDATE SKIP LOCKED`.
 *
 * The database is a throwaway one of its own (`zenister_testing`), created
 * when missing, migrated from scratch once per process and emptied before
 * every test. NEVER the development database: see PostgresTestDatabase.
 *
 * When Postgres cannot be reached the tests are skipped, unless
 * PG_TEST_REQUIRED is set (CI), which makes that a failure.
 *
 * Two connections to the same database are set up, `pgsql_testing` (the
 * default) and `pgsql_testing_b` (PostgresTestDatabase::CONNECTION and ::SECOND_CONNECTION), so a test can be two workers at once.
 */
trait UsesPostgres
{
    private static bool $postgresMigrated = false;

    /**
     * Called by the framework's test case after the app has booted.
     */
    protected function setUpUsesPostgres(): void
    {
        // Throws for any name that does not end in `_testing`, before anything is touched.
        $database = PostgresTestDatabase::name();
        $config = PostgresTestDatabase::config((array) config('database.connections.pgsql'), $database);

        $problem = PostgresTestDatabase::prepare($config);

        if ($problem !== null) {
            if (PostgresTestDatabase::required()) {
                $this->fail("PG_TEST_REQUIRED is set, and {$problem}");
            }

            $this->markTestSkipped($problem);
        }

        config([
            'database.connections.'.PostgresTestDatabase::CONNECTION => $config,
            'database.connections.'.PostgresTestDatabase::SECOND_CONNECTION => $config,
            'database.default' => PostgresTestDatabase::CONNECTION,
        ]);

        DB::purge(PostgresTestDatabase::CONNECTION);
        DB::purge(PostgresTestDatabase::SECOND_CONNECTION);
        DB::setDefaultConnection(PostgresTestDatabase::CONNECTION);

        // The last word is the server's: what is about to be wiped is what was asked for.
        foreach ([PostgresTestDatabase::CONNECTION, PostgresTestDatabase::SECOND_CONNECTION] as $connection) {
            $actual = (string) DB::connection($connection)->scalar('select current_database()');

            if ($actual !== $database || PostgresTestDatabase::assertSafe($actual) !== $database) {
                throw new RuntimeException("The Postgres tests are connected to [{$actual}], not to [{$database}]. Nothing was changed.");
            }
        }

        if (! self::$postgresMigrated) {
            Artisan::call('migrate:fresh', ['--database' => PostgresTestDatabase::CONNECTION, '--force' => true]);
            self::$postgresMigrated = true;
        } else {
            $this->emptyPostgres();
        }

        $this->beforeApplicationDestroyed(function () {
            foreach ([PostgresTestDatabase::CONNECTION, PostgresTestDatabase::SECOND_CONNECTION] as $connection) {
                while (DB::connection($connection)->transactionLevel() > 0) {
                    DB::connection($connection)->rollBack();
                }

                DB::disconnect($connection);
            }
        });
    }

    /**
     * Empty every table but the migrations' own.
     */
    private function emptyPostgres(): void
    {
        $tables = array_map(
            fn (object $row): string => '"'.$row->tablename.'"',
            DB::connection(PostgresTestDatabase::CONNECTION)->select("select tablename from pg_tables where schemaname = 'public' and tablename <> 'migrations'"),
        );

        if ($tables !== []) {
            DB::connection(PostgresTestDatabase::CONNECTION)->statement('truncate table '.implode(', ', $tables).' restart identity cascade');
        }
    }

    /**
     * Run something as "the other worker": on the second connection.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function asOtherWorker(callable $callback): mixed
    {
        DB::setDefaultConnection(PostgresTestDatabase::SECOND_CONNECTION);

        try {
            return $callback();
        } finally {
            DB::setDefaultConnection(PostgresTestDatabase::CONNECTION);
        }
    }
}
