<?php

namespace Tests\Support;

use RuntimeException;

/**
 * ENV-1: the automated suite wipes and migrates its database (RefreshDatabase, migrate:fresh). This guard refuses to run it
 * against anything that is not an explicitly allowed throw-away database, so a mis-pointed environment variable can never
 * reset an operational database. It runs before the application touches the database.
 *
 * Allowed: the in-memory SQLite default, the dedicated PostgreSQL test database `ddp_test`, and the randomly named
 * per-run race databases created by the concurrency harness.
 */
final class TestDatabaseGuard
{
    private const ALLOWED_NAMES = ['/^ddp_test$/', '/^ddp_payment_race_[0-9a-f]{16}$/'];

    /** @param array<string, mixed> $connection */
    public static function assertSafe(string $appEnv, string $defaultConnection, array $connection): void
    {
        if ($appEnv !== 'testing') {
            throw new RuntimeException("Refusing to run tests: APP_ENV is '{$appEnv}', not 'testing'.");
        }
        $driver = (string) ($connection['driver'] ?? '');
        $database = (string) ($connection['database'] ?? '');
        if ($driver === 'sqlite') {
            if ($database === ':memory:' || str_contains($database, 'testing')) {
                return;
            }
            throw new RuntimeException("Refusing to run tests: SQLite database '{$database}' is not :memory:.");
        }
        foreach (self::ALLOWED_NAMES as $pattern) {
            if (preg_match($pattern, $database) === 1) {
                return;
            }
        }

        throw new RuntimeException("Refusing to run tests: database '{$database}' on connection '{$defaultConnection}' is not an allowed test database.");
    }
}
