<?php

namespace Tests;

use Database\Seeders\RbacMatrixSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\TestDatabaseGuard;

abstract class TestCase extends BaseTestCase
{
    /**
     * Creates the application.
     *
     * @return Application
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        // ENV-1: never let the suite wipe a database that is not an explicitly allowed throw-away one.
        $default = (string) config('database.default');
        TestDatabaseGuard::assertSafe($app->environment(), $default, (array) config("database.connections.{$default}"));

        return $app;
    }

    /**
     * Seed the default RBAC matrix once the database is available.
     *
     * The RBAC middleware treats a missing (role, menu_key) row as `none`,
     * so without this every authenticated test request would 403. Seeding
     * here keeps the ~49 existing RefreshDatabase tests green without each
     * one having to call the seeder. Guarded by Schema::hasTable so tests
     * that never touch the database (no RefreshDatabase) are unaffected.
     *
     * Runs after parent::setUp() so RefreshDatabase has already migrated.
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (Schema::hasTable('menu_definitions')) {
            $this->seed(RbacMatrixSeeder::class);
        }
    }
}
