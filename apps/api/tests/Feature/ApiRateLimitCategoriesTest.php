<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * BD-05: risk-based API rate limiting. The production default stays the single 60/min/user `api` limiter; the
 * per-category limiters (lookup, report, POS checkout, payment verification, refund/reversal) are opt-in budgets that
 * only act when their environment value is set, and they are independent of each other and of the general budget.
 */
class ApiRateLimitCategoriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function headersFor(User $user): array
    {
        return ['Authorization' => 'Bearer '.app(AuthService::class)->createToken($user)['token']];
    }

    private function pendingPayment(string $key): Payment
    {
        $outlet = Outlet::factory()->create();
        $order = Order::create([
            'order_id' => 'ORD-RL-'.$key, 'outlet_id' => $outlet->id, 'status' => 'Delivered',
            'total_amount' => '1000.00', 'paid_amount' => 0, 'idempotency_key' => 'order-'.$key,
        ]);

        return Payment::query()->create([
            'order_id' => $order->id, 'outlet_id' => $outlet->id, 'amount' => '1.00', 'payment_method' => 'bank_transfer',
            'status' => 'pending_verification', 'idempotency_key' => $key,
        ]);
    }

    private function limit(string $name, ?User $user = null, string $ip = '10.0.0.1')
    {
        $request = Request::create('/api/x', 'GET', server: ['REMOTE_ADDR' => $ip]);
        if ($user) {
            $request->setUserResolver(fn () => $user);
        }

        return RateLimiter::limiter($name)($request);
    }

    public function test_defaults_leave_production_behaviour_unchanged(): void
    {
        $this->assertSame(60, config('api.rate_limit_per_minute'));
        foreach (['lookup', 'report', 'pos_checkout', 'payment_verify', 'payment_reverse'] as $category) {
            $this->assertNull(config("api.category_rate_limits.$category"), "$category must be opt-in");
            $this->assertInstanceOf(Unlimited::class, $this->limit("api-$category"), "$category adds no extra limit by default");
        }
    }

    public function test_a_configured_category_uses_its_value_and_is_keyed_per_user_with_ip_fallback(): void
    {
        config(['api.category_rate_limits.pos_checkout' => 30]);
        $a = User::factory()->admin()->create();
        $b = User::factory()->admin()->create();

        $this->assertSame(30, $this->limit('api-pos_checkout', $a)->maxAttempts);
        $this->assertNotSame($this->limit('api-pos_checkout', $a)->key, $this->limit('api-pos_checkout', $b)->key);
        $this->assertSame($this->limit('api-pos_checkout', $a, '10.0.0.1')->key, $this->limit('api-pos_checkout', $a, '10.0.0.9')->key, 'an authenticated user is keyed by id, not by address');
        $this->assertNotSame($this->limit('api-pos_checkout', null, '10.0.0.1')->key, $this->limit('api-pos_checkout', null, '10.0.0.2')->key, 'unauthenticated callers fall back to the IP');
    }

    public function test_invalid_environment_values_fall_back_to_no_extra_limit(): void
    {
        foreach (['0', '-5', 'abc', ''] as $raw) {
            putenv('API_RATE_LIMIT_PAYMENT_REVERSE_PER_MINUTE='.$raw);
            $_ENV['API_RATE_LIMIT_PAYMENT_REVERSE_PER_MINUTE'] = $raw;
            $config = require base_path('config/api.php');
            $this->assertNull($config['category_rate_limits']['payment_reverse'], "value '$raw' must not create a limit");
        }
        putenv('API_RATE_LIMIT_PAYMENT_REVERSE_PER_MINUTE');
        unset($_ENV['API_RATE_LIMIT_PAYMENT_REVERSE_PER_MINUTE']);
    }

    public function test_the_reversal_budget_returns_429_with_retry_after_and_is_independent_of_other_routes(): void
    {
        config(['api.category_rate_limits.payment_reverse' => 2]);
        $owner = User::factory()->platformOwner()->create();
        $payment = $this->pendingPayment('rl-1');

        // Each attempt is rejected by validation/business rules (not by the limiter) until the budget is spent.
        for ($i = 0; $i < 2; $i++) {
            $this->withHeaders($this->headersFor($owner))->postJson("/api/payments/{$payment->id}/reverse", [])->assertStatus(422);
        }

        $limited = $this->withHeaders($this->headersFor($owner))->postJson("/api/payments/{$payment->id}/reverse", []);
        $limited->assertStatus(429);
        $this->assertNotNull($limited->headers->get('Retry-After'));
        $this->assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));

        // Other routes keep their own budget (per-user/IP isolation is asserted at limiter level above and live in the
        // evidence run: the in-process test client reuses one JWT guard, so two HTTP users in one test are not independent).
        $this->withHeaders($this->headersFor($owner))->getJson('/api/auth/me')->assertOk();
    }

    public function test_the_limiter_does_not_alter_financial_state_when_it_rejects(): void
    {
        config(['api.category_rate_limits.payment_verify' => 1]);
        $owner = User::factory()->platformOwner()->create();
        $payment = $this->pendingPayment('rl-2');

        // A request the business rules reject (unknown payment) still spends budget; the next one is cut off before any
        // controller or service runs, so the real pending payment is untouched.
        $this->withHeaders($this->headersFor($owner))->postJson('/api/payments/999999/verify', [])->assertNotFound();
        $before = Payment::query()->count();
        $this->withHeaders($this->headersFor($owner))->postJson("/api/payments/{$payment->id}/verify", [])->assertStatus(429);

        $this->assertSame($before, Payment::query()->count());
        $this->assertSame('pending_verification', $payment->fresh()->status);
    }

    public function test_a_spoofed_forwarded_header_cannot_reset_an_unauthenticated_budget_without_a_trusted_proxy(): void
    {
        config(['api.rate_limit_per_minute' => 3]);

        foreach (['1.1.1.1', '2.2.2.2', '3.3.3.3'] as $spoofed) {
            $this->withHeaders(['X-Forwarded-For' => $spoofed])->getJson('/api/auth/me')->assertUnauthorized();
        }

        $this->withHeaders(['X-Forwarded-For' => '4.4.4.4'])->getJson('/api/auth/me')->assertStatus(429);
    }

    public function test_retry_after_is_readable_by_the_browser_across_origins(): void
    {
        $origin = config('cors.allowed_origins')[0];
        $response = $this->withHeaders(['Origin' => $origin])->getJson('/api/auth/me');

        $exposed = strtolower((string) $response->headers->get('Access-Control-Expose-Headers'));
        $this->assertStringContainsString('retry-after', $exposed);
    }
}
