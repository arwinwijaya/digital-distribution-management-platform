<?php

namespace Tests\Unit;

use App\Providers\AppServiceProvider;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use Tests\TestCase;

/**
 * ENV-1: migrate:fresh / db:wipe style commands are refused wherever APP_ENV=production. Only the application's own flag is
 * inspected; no database is touched and no command is executed.
 */
class DestructiveCommandGuardTest extends TestCase
{
    protected function tearDown(): void
    {
        DB::prohibitDestructiveCommands(false);
        parent::tearDown();
    }

    private function prohibited(string $command): bool
    {
        return (bool) (new ReflectionProperty($command, 'prohibitedFromRunning'))->getValue();
    }

    public function test_destructive_commands_are_prohibited_in_production_and_allowed_elsewhere(): void
    {
        $original = $this->app['env'];

        $this->app['env'] = 'production';
        (new AppServiceProvider($this->app))->boot();
        $this->assertTrue($this->prohibited(FreshCommand::class));
        $this->assertTrue($this->prohibited(WipeCommand::class));

        $this->app['env'] = 'staging';
        (new AppServiceProvider($this->app))->boot();
        $this->assertFalse($this->prohibited(FreshCommand::class), 'a non-production stack keeps the commands available');

        $this->app['env'] = $original;
    }
}
