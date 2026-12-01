<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestDatabaseGuard;

/** ENV-1: destructive test preparation can never target an operational database. */
class TestDatabaseGuardTest extends TestCase
{
    public function test_allows_the_in_memory_database_the_test_database_and_race_databases(): void
    {
        TestDatabaseGuard::assertSafe('testing', 'sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
        TestDatabaseGuard::assertSafe('testing', 'pgsql', ['driver' => 'pgsql', 'database' => 'ddp_test']);
        TestDatabaseGuard::assertSafe('testing', 'pgsql_payment_race', ['driver' => 'pgsql', 'database' => 'ddp_payment_race_0123456789abcdef']);
        $this->addToAssertionCount(1);
    }

    /** @dataProvider unsafe */
    public function test_refuses_operational_or_unknown_databases(string $env, array $connection): void
    {
        $this->expectException(RuntimeException::class);
        TestDatabaseGuard::assertSafe($env, 'pgsql', $connection);
    }

    public static function unsafe(): array
    {
        return [
            'operational database' => ['testing', ['driver' => 'pgsql', 'database' => 'ddp_database']],
            'test name with suffix' => ['testing', ['driver' => 'pgsql', 'database' => 'ddp_test_prod']],
            'race name with wrong id' => ['testing', ['driver' => 'pgsql', 'database' => 'ddp_payment_race_zz']],
            'production environment' => ['production', ['driver' => 'pgsql', 'database' => 'ddp_test']],
            'local environment' => ['local', ['driver' => 'sqlite', 'database' => ':memory:']],
            'sqlite file' => ['testing', ['driver' => 'sqlite', 'database' => '/var/data/app.sqlite']],
        ];
    }
}
