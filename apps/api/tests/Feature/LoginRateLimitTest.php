<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Approved SEC-1: login brute-force protection that cannot be turned into audit-table or enumeration leaks. */
class LoginRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private function attempt(string $email, string $password = 'wrong-password', array $server = []): TestResponse
    {
        return $this->withServerVariables($server)->postJson('/api/auth/login', ['email' => $email, 'password' => $password]);
    }

    private function statuses(int $count, string $email, array $server = []): array
    {
        return array_map(fn () => $this->attempt($email, 'wrong-password', $server)->status(), range(1, $count));
    }

    public function test_one_client_is_throttled_on_one_account_after_ten_attempts_with_retry_after(): void
    {
        User::factory()->admin()->create(['email' => 'victim@ddp.test', 'password' => Hash::make('right-password')]);

        $this->assertSame(array_fill(0, 10, 401), $this->statuses(10, 'victim@ddp.test'));
        $blocked = $this->attempt('victim@ddp.test');

        $blocked->assertStatus(429)->assertJsonPath('status', 'error')->assertHeader('Retry-After');
        $this->assertGreaterThan(0, (int) $blocked->headers->get('Retry-After'));
        // Even the CORRECT password is refused while locked out: the check happens before credentials are examined.
        $this->attempt('victim@ddp.test', 'right-password')->assertStatus(429);
    }

    public function test_the_throttle_response_is_identical_for_existing_and_unknown_accounts(): void
    {
        User::factory()->admin()->create(['email' => 'real@ddp.test', 'password' => Hash::make('pw-123456')]);
        $this->statuses(10, 'real@ddp.test');
        $this->statuses(10, 'ghost@ddp.test');

        $real = $this->attempt('real@ddp.test');
        $ghost = $this->attempt('ghost@ddp.test');

        $this->assertSame(429, $real->status());
        $this->assertSame(429, $ghost->status());
        $this->assertSame($real->json('message'), $ghost->json('message'));
        $this->assertSame(array_keys($real->json()), array_keys($ghost->json()), 'no account-enumeration signal in the shape');
    }

    public function test_other_accounts_from_the_same_client_are_not_locked_by_one_accounts_counter(): void
    {
        $this->statuses(10, 'one@ddp.test');
        $this->attempt('one@ddp.test')->assertStatus(429);

        $this->attempt('two@ddp.test')->assertStatus(401);
    }

    public function test_one_client_spraying_many_accounts_hits_the_per_ip_limit(): void
    {
        $statuses = [];
        foreach (range(1, 31) as $i) {
            $statuses[] = $this->attempt("spray{$i}@ddp.test")->status();
        }

        $this->assertSame(array_fill(0, 30, 401), array_slice($statuses, 0, 30));
        $this->assertSame(429, $statuses[30]);
    }

    public function test_a_distributed_attack_on_one_account_is_bounded_without_relying_on_the_client_ip(): void
    {
        $statuses = [];
        foreach (range(1, 61) as $i) {
            // Each attempt arrives "from" a fresh address, so neither IP-based counter ever fills.
            $statuses[] = $this->attempt('target@ddp.test', 'wrong-password', ['REMOTE_ADDR' => '10.20.'.intdiv($i, 250).'.'.($i % 250 + 1)])->status();
        }

        $this->assertSame(array_fill(0, 60, 401), array_slice($statuses, 0, 60));
        $this->assertSame(429, $statuses[60], 'the per-account cap holds even when every request has a different source IP');
    }

    public function test_a_client_supplied_forwarded_header_cannot_reset_the_counter_when_proxies_are_not_trusted(): void
    {
        $statuses = [];
        foreach (range(1, 11) as $i) {
            $statuses[] = $this->withHeader('X-Forwarded-For', "203.0.113.{$i}")->postJson('/api/auth/login', ['email' => 'xff@ddp.test', 'password' => 'x'])->status();
        }

        $this->assertSame(429, $statuses[10]);
    }

    public function test_a_successful_login_clears_the_account_and_ip_counter_and_legitimate_use_continues(): void
    {
        User::factory()->admin()->create(['email' => 'legit@ddp.test', 'password' => Hash::make('right-password')]);

        $this->assertSame(array_fill(0, 9, 401), $this->statuses(9, 'legit@ddp.test'));
        $this->attempt('legit@ddp.test', 'right-password')->assertOk();
        $this->assertSame(array_fill(0, 9, 401), $this->statuses(9, 'legit@ddp.test'), 'the success reset the window');
    }

    public function test_the_lockout_expires(): void
    {
        $this->statuses(10, 'later@ddp.test');
        $this->attempt('later@ddp.test')->assertStatus(429);

        $this->travel(2)->minutes();

        $this->attempt('later@ddp.test')->assertStatus(401);
    }

    public function test_a_flood_cannot_grow_the_audit_table_per_request_and_stores_no_credentials(): void
    {
        User::factory()->admin()->create(['email' => 'flood@ddp.test', 'password' => Hash::make('right-password')]);

        $this->statuses(10, 'flood@ddp.test');
        foreach (range(1, 6) as $i) {
            $this->attempt('flood@ddp.test')->assertStatus(429);
        }

        $this->assertSame(5, AuditLog::where('action', 'auth.login_failed')->count(), 'failure rows are capped per account+IP');
        $this->assertSame(1, AuditLog::where('action', 'auth.login_throttled')->count(), 'one event per lockout window, not per request');
        $everything = json_encode(AuditLog::all()->toArray());
        foreach (['flood@ddp.test', 'wrong-password', 'right-password'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
        $this->assertSame('failure', AuditLog::where('action', 'auth.login_throttled')->first()->result);
    }

    public function test_a_normal_login_is_unaffected(): void
    {
        User::factory()->admin()->create(['email' => 'normal@ddp.test', 'password' => Hash::make('right-password')]);

        $this->attempt('normal@ddp.test', 'right-password')->assertOk()->assertJsonStructure(['data' => ['token', 'user']]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'result' => 'success']);
    }
}
