<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** E.5: liveness stays cheap and dependency-free; readiness proves the database answers and never leaks why it does not. */
class HealthReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_liveness_is_unauthenticated_and_touches_no_dependency(): void
    {
        $this->getJson('/api/health')->assertOk()->assertJsonPath('status', 'healthy');
    }

    public function test_readiness_reports_the_database_check_without_authentication(): void
    {
        $this->getJson('/api/health/ready')
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('checks.database', 'ok');
    }

    public function test_readiness_answers_503_and_leaks_nothing_when_the_database_is_unreachable(): void
    {
        DB::shouldReceive('select')->andThrow(new \RuntimeException('SQLSTATE[08006] could not connect to host db.internal user ddp_secret_user'));

        $response = $this->getJson('/api/health/ready');

        $response->assertStatus(503)->assertJsonPath('status', 'unavailable')->assertJsonPath('checks.database', 'failed');
        $body = $response->getContent();
        foreach (['SQLSTATE', 'db.internal', 'ddp_secret_user', 'RuntimeException'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    public function test_health_endpoints_return_the_correlation_id_header(): void
    {
        $this->withHeaders(['X-Correlation-ID' => 'drill-123'])->getJson('/api/health/ready')->assertHeader('X-Correlation-ID', 'drill-123');
    }
}
