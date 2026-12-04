<?php

namespace Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** The production request limit stays 60/min unless the environment explicitly overrides it (E2E stack only). */
class ApiRateLimitConfigTest extends TestCase
{
    private function maxAttempts(): int
    {
        $limit = RateLimiter::limiter('api')(Request::create('/api/health'));

        return $limit->maxAttempts;
    }

    public function test_default_limit_is_sixty_per_minute(): void
    {
        $this->assertSame(60, config('api.rate_limit_per_minute'));
        $this->assertSame(60, $this->maxAttempts());
    }

    public function test_environment_override_is_honoured(): void
    {
        config(['api.rate_limit_per_minute' => 600]);

        $this->assertSame(600, $this->maxAttempts());
    }
}
