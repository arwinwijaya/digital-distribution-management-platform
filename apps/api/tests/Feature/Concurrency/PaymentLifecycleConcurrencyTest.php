<?php

namespace Tests\Feature\Concurrency;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PaymentConcurrencyHarness;
use Tests\Support\PostgresRaceProbe;
use Tests\TestCase;

/**
 * Real-PostgreSQL races for the approved B2B payment lifecycle. Each scenario sends two genuine HTTP
 * requests at two separate PHP servers sharing one scratch database; a barrier inside the transition
 * holds both inside their transaction before either takes a lock, so the race is deterministic.
 * Skipped (never silently passed) when PostgreSQL is unreachable.
 */
class PaymentLifecycleConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private const CONN = PaymentConcurrencyHarness::CONNECTION;

    private ?PaymentConcurrencyHarness $harness = null;

    /** @var array<string, User> */
    private array $users = [];

    private Order $order;

    protected function tearDown(): void
    {
        $this->harness?->close();
        parent::tearDown();
    }

    private function boot(): void
    {
        if (! PostgresRaceProbe::isAvailable()) {
            $this->markTestSkipped('PostgreSQL race database is unreachable; skipping payment lifecycle concurrency coverage.');
        }
        $this->harness = new PaymentConcurrencyHarness;
        $this->harness->prepare();
        $fixture = $this->harness->createLifecycleFixture();
        $this->order = $fixture['order'];
        $this->users = $fixture['users'];
        $this->harness->startServers();
    }

    /** @return array{method: string, path: string, token: string, body: array<string, mixed>} */
    private function request(string $as, string $action, int $paymentId, array $body = []): array
    {
        return [
            'method' => 'POST',
            'path' => "/api/payments/{$paymentId}/{$action}",
            'token' => $this->harness->loginAs($this->users[$as]->email),
            'body' => $body,
        ];
    }

    /** @param array<int, array{status: int}> $responses @return list<int> */
    private function statuses(array $responses): array
    {
        $statuses = array_column($responses, 'status');
        sort($statuses);

        return $statuses;
    }

    private function payment(int $id): Payment
    {
        return Payment::on(self::CONN)->findOrFail($id);
    }

    private function invoice(): Invoice
    {
        return Invoice::on(self::CONN)->where('order_id', $this->order->id)->firstOrFail();
    }

    private function orderRow(): Order
    {
        return Order::on(self::CONN)->findOrFail($this->order->id);
    }

    private function auditCount(string $action): int
    {
        return AuditLog::on(self::CONN)->where('action', $action)->count();
    }

    public function test_two_reviewers_verifying_the_same_payment_apply_it_exactly_once(): void
    {
        $this->boot();
        $payment = $this->harness->insertPayment($this->order, 'lc-a', '40000.00', 'pending_verification', $this->users['admin_a']);

        $responses = $this->harness->runConcurrentRequests([
            $this->request('admin_b', 'verify', $payment->id),
            $this->request('admin_c', 'verify', $payment->id),
        ]);

        $this->assertSame([200, 409], $this->statuses($responses));
        $this->assertSame('completed', $this->payment($payment->id)->status);
        $this->assertSame('40000.00', (string) $this->orderRow()->paid_amount);
        $this->assertSame('60000.00', (string) $this->invoice()->balance_amount);
        $this->assertSame(1, $this->auditCount('payment.verified'));
    }

    public function test_retried_verification_by_the_same_reviewer_is_idempotent_under_concurrency(): void
    {
        $this->boot();
        $payment = $this->harness->insertPayment($this->order, 'lc-b', '40000.00', 'pending_verification', $this->users['admin_a']);

        $responses = $this->harness->runConcurrentRequests([
            $this->request('admin_b', 'verify', $payment->id),
            $this->request('admin_b', 'verify', $payment->id),
        ]);

        $this->assertSame([200, 200], $this->statuses($responses));
        $this->assertSame('40000.00', (string) $this->orderRow()->paid_amount, 'a duplicate request must not double-apply');
        $this->assertSame(1, $this->auditCount('payment.verified'));
    }

    public function test_two_users_reversing_the_same_payment_create_one_reversal(): void
    {
        $this->boot();
        $payment = $this->harness->insertPayment($this->order, 'lc-c', '40000.00', 'completed', $this->users['admin_a']);

        $responses = $this->harness->runConcurrentRequests([
            $this->request('owner', 'reverse', $payment->id, ['reason' => 'Posted to the wrong invoice']),
            $this->request('admin_c', 'reverse', $payment->id, ['reason' => 'Duplicate entry noticed']),
        ]);

        $this->assertSame([201, 409], $this->statuses($responses));
        $this->assertSame(1, PaymentReversal::on(self::CONN)->count());
        $this->assertSame('reversed', $this->payment($payment->id)->status);
        $this->assertSame('0.00', (string) $this->orderRow()->paid_amount);
        $this->assertSame('100000.00', (string) $this->invoice()->balance_amount, 'the balance is restored exactly once');
        $this->assertSame('Delivered', $this->orderRow()->status);
        $this->assertSame(1, $this->auditCount('payment.reversed'));
    }

    public function test_reversal_retries_with_one_idempotency_key_create_one_reversal(): void
    {
        $this->boot();
        $payment = $this->harness->insertPayment($this->order, 'lc-d', '40000.00', 'completed', $this->users['admin_a']);
        $body = ['reason' => 'Reversal retried by the client', 'idempotency_key' => 'retry-1'];

        $responses = $this->harness->runConcurrentRequests([
            $this->request('owner', 'reverse', $payment->id, $body),
            $this->request('owner', 'reverse', $payment->id, $body),
        ]);

        $this->assertSame([200, 201], $this->statuses($responses));
        $this->assertSame(1, PaymentReversal::on(self::CONN)->count());
        $this->assertSame('100000.00', (string) $this->invoice()->balance_amount);
    }

    public function test_simultaneous_verify_and_reject_leave_one_consistent_outcome(): void
    {
        $this->boot();
        $payment = $this->harness->insertPayment($this->order, 'lc-e', '40000.00', 'pending_verification', $this->users['admin_a']);

        $responses = $this->harness->runConcurrentRequests([
            $this->request('admin_b', 'verify', $payment->id),
            $this->request('admin_c', 'reject', $payment->id, ['reason' => 'Not found on the bank statement']),
        ]);

        $this->assertSame([200, 409], $this->statuses($responses));
        $final = $this->payment($payment->id)->status;
        $this->assertContains($final, ['completed', 'rejected']);
        // Whichever won, money and status agree: a rejected payment never leaves a balance effect behind.
        $expectedPaid = $final === 'completed' ? '40000.00' : '0.00';
        $this->assertSame($expectedPaid, (string) $this->orderRow()->paid_amount);
        $this->assertSame($final === 'completed' ? 1 : 0, $this->auditCount('payment.verified'));
        $this->assertSame($final === 'rejected' ? 1 : 0, $this->auditCount('payment.rejected'));
    }

    public function test_concurrent_verification_and_reversal_of_different_payments_keep_the_invoice_consistent(): void
    {
        $this->boot();
        $effective = $this->harness->insertPayment($this->order, 'lc-f1', '60000.00', 'completed', $this->users['admin_a']);
        $pending = $this->harness->insertPayment($this->order, 'lc-f2', '30000.00', 'pending_verification', $this->users['admin_a']);

        $responses = $this->harness->runConcurrentRequests([
            $this->request('owner', 'reverse', $effective->id, ['reason' => 'Wrong invoice, reposting below']),
            $this->request('admin_b', 'verify', $pending->id),
        ]);

        $this->assertSame([200, 201], $this->statuses($responses));
        $this->assertSame('reversed', $this->payment($effective->id)->status);
        $this->assertSame('completed', $this->payment($pending->id)->status);
        // Only the verified 30,000 remains effective; header, order and invoice all agree.
        $this->assertSame('30000.00', (string) $this->orderRow()->paid_amount);
        $this->assertSame('70000.00', (string) $this->invoice()->balance_amount);
        $this->assertSame('30000.00', (string) $this->invoice()->paid_amount);
        $this->assertSame('Partially Paid', $this->orderRow()->status);
        $this->assertSame(Invoice::PARTIALLY_PAID, $this->invoice()->status);
        $effectiveSum = (float) Payment::on(self::CONN)->where('order_id', $this->order->id)->where('status', 'completed')->sum('amount');
        $this->assertSame(30000.0, $effectiveSum);
    }

    public function test_concurrent_cash_payments_cannot_overpay_one_invoice(): void
    {
        $this->boot();
        $token = $this->harness->loginAs($this->users['finance']->email);
        $submit = fn (string $key) => [
            'method' => 'POST', 'path' => '/api/payments', 'token' => $token,
            'body' => ['order_id' => $this->order->id, 'amount' => '60000.00', 'payment_method' => 'cash', 'idempotency_key' => $key],
        ];

        $responses = $this->harness->runConcurrentRequests([$submit('over-1'), $submit('over-2')]);

        $this->assertSame([201, 422], $this->statuses($responses));
        $this->assertSame(1, Payment::on(self::CONN)->where('status', 'completed')->count());
        $this->assertSame('60000.00', (string) $this->orderRow()->paid_amount);
        $this->assertSame('40000.00', (string) $this->invoice()->balance_amount);
    }

    public function test_maker_checker_is_enforced_for_direct_api_calls_even_when_racing(): void
    {
        $this->boot();
        $payment = $this->harness->insertPayment($this->order, 'lc-g', '40000.00', 'pending_verification', $this->users['admin_a']);

        $responses = $this->harness->runConcurrentRequests([
            $this->request('admin_a', 'verify', $payment->id),  // the recorder verifying their own payment
            $this->request('admin_b', 'verify', $payment->id),
        ]);

        $this->assertSame([200, 403], $this->statuses($responses));
        $this->assertSame($this->users['admin_b']->id, (int) $this->payment($payment->id)->verified_by);
        $this->assertSame(1, AuditLog::on(self::CONN)->where('action', 'payment.verify_denied')->where('result', 'failure')->count(), 'the denial survives the rollback');
        $this->assertSame('40000.00', (string) $this->orderRow()->paid_amount);
    }

    public function test_a_failed_verification_rolls_back_every_related_change(): void
    {
        $this->boot();
        // 150,000 against a 100,000 invoice: submission checks are bypassed on purpose to reach the verify-time check.
        $payment = $this->harness->insertPayment($this->order, 'lc-h', '150000.00', 'pending_verification', $this->users['admin_a']);

        $responses = $this->harness->runConcurrentRequests([
            $this->request('admin_b', 'verify', $payment->id),
            $this->request('admin_c', 'verify', $payment->id),
        ]);

        $this->assertSame([422, 422], $this->statuses($responses));
        $this->assertSame('pending_verification', $this->payment($payment->id)->status);
        $this->assertNull($this->payment($payment->id)->verified_by);
        $this->assertSame('0.00', (string) $this->orderRow()->paid_amount);
        $this->assertSame('100000.00', (string) $this->invoice()->balance_amount);
        $this->assertSame(0, $this->auditCount('payment.verified'));
    }
}
