<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\Product;
use App\Models\User;
use App\Services\AuthService;
use App\Services\CreditLimitService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Approved B2B payment lifecycle: pending/verified/rejected/reversed, maker-checker, immutable reversal. */
class PaymentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function headers(User $user): array
    {
        return ['Authorization' => 'Bearer '.app(AuthService::class)->createToken($user)['token']];
    }

    /** @return array{0: Outlet, 1: Order, 2: Invoice} */
    private function deliveredOrder(string $total = '1000000.00'): array
    {
        $outlet = Outlet::factory()->create();
        $order = Order::create([
            'order_id' => 'ORD-LC-'.(++$this->seq), 'outlet_id' => $outlet->id, 'status' => 'Delivered',
            'total_amount' => $total, 'paid_amount' => 0, 'idempotency_key' => 'lc-order-'.$this->seq,
        ]);
        $invoice = DB::transaction(fn () => app(InvoiceService::class)->createForApprovedOrder(Order::lockForUpdate()->findOrFail($order->id)));

        return [$outlet, $order, $invoice];
    }

    private function submit(User $by, Order $order, string $amount, string $method = 'bank_transfer', ?string $key = null): TestResponse
    {
        return $this->withHeaders($this->headers($by))->postJson('/api/payments', [
            'order_id' => $order->id, 'amount' => $amount, 'payment_method' => $method, 'idempotency_key' => $key ?? 'lc-pay-'.(++$this->seq),
        ]);
    }

    private function act(User $by, string $action, int $paymentId, array $body = []): TestResponse
    {
        return $this->withHeaders($this->headers($by))->postJson("/api/payments/{$paymentId}/{$action}", $body);
    }

    /** Submit as one admin and verify as another, returning the effective payment. */
    private function effective(Order $order, string $amount, User $maker, User $checker): Payment
    {
        $id = $this->submit($maker, $order, $amount)->assertCreated()->json('data.id');
        $this->act($checker, 'verify', $id, ['verification_reference' => 'REF-'.$id])->assertOk();

        return Payment::findOrFail($id);
    }

    public function test_outlet_submission_is_pending_and_has_no_financial_effect(): void
    {
        [$outlet, $order, $invoice] = $this->deliveredOrder();
        $outletUser = User::factory()->outlet()->create();
        $outlet->update(['user_id' => $outletUser->id]);
        $before = app(CreditLimitService::class)->summary($outlet);

        $response = $this->submit($outletUser, $order, '400000.00')->assertCreated();

        $response->assertJsonPath('data.status', 'pending_verification')->assertJsonPath('data.recorded_by', $outletUser->id);
        $this->assertSame('0.00', (string) $order->fresh()->paid_amount);
        $this->assertSame('Delivered', $order->fresh()->status);
        $this->assertSame('unpaid', $invoice->fresh()->status);
        $this->assertSame('1000000.00', (string) $invoice->fresh()->balance_amount);
        $this->assertSame($before, app(CreditLimitService::class)->summary($outlet), 'a pending payment must not change credit exposure');
        $this->assertNull(Payment::first()->receipt_reference, 'no receipt for an unverified payment');
    }

    public function test_reviewer_verification_applies_the_payment_and_records_who_and_when(): void
    {
        [, $order, $invoice] = $this->deliveredOrder();
        $maker = User::factory()->admin()->create();
        $checker = User::factory()->admin()->create();

        $payment = $this->effective($order, '400000.00', $maker, $checker);

        $this->assertSame('completed', $payment->status);
        $this->assertSame('reviewer', $payment->verification_source);
        $this->assertSame($checker->id, (int) $payment->verified_by);
        $this->assertSame($maker->id, (int) $payment->recorded_by);
        $this->assertNotNull($payment->verified_at);
        $this->assertSame('REF-'.$payment->id, $payment->verification_reference);
        $this->assertNotNull($payment->receipt_reference);
        $this->assertSame('400000.00', (string) $order->fresh()->paid_amount);
        $this->assertSame('Partially Paid', $order->fresh()->status);
        $this->assertSame('partially_paid', $invoice->fresh()->status);
        $this->assertSame('600000.00', (string) $invoice->fresh()->balance_amount);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.verified', 'entity_id' => (string) $payment->id, 'user_id' => $checker->id]);
    }

    public function test_platform_owner_can_list_payments_but_unrelated_roles_still_cannot(): void
    {
        // platform_owner is a superset of admin (worktree spec: /payments -> admin, finance, platform_owner; UAT-FIN-05).
        [, $order] = $this->deliveredOrder();
        $maker = User::factory()->admin()->create();
        $payment = $this->submit($maker, $order, '100000.00')->assertCreated()->json('data');

        $owner = User::factory()->platformOwner()->create();
        $this->withHeaders($this->headers($owner))->getJson('/api/payments')
            ->assertOk()
            ->assertJsonPath('data.0.id', $payment['id']);

        foreach (['sales', 'driver', 'supplier'] as $role) {
            $this->withHeaders($this->headers(User::factory()->{$role}()->create()))->getJson('/api/payments')->assertForbidden();
        }
    }

    public function test_maker_cannot_verify_or_reject_their_own_submission(): void
    {
        [, $order] = $this->deliveredOrder();
        $maker = User::factory()->admin()->create();
        $id = $this->submit($maker, $order, '100000.00')->assertCreated()->json('data.id');

        $this->act($maker, 'verify', $id)->assertForbidden();
        $this->act($maker, 'reject', $id, ['reason' => 'changed my mind'])->assertForbidden();

        $this->assertSame('pending_verification', Payment::findOrFail($id)->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.verify_denied', 'result' => 'failure', 'user_id' => $maker->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.reject_denied', 'result' => 'failure']);
    }

    public function test_finance_cash_is_trusted_but_finance_non_cash_still_needs_a_reviewer(): void
    {
        [, $order, $invoice] = $this->deliveredOrder();
        $finance = User::factory()->finance()->create();

        $cash = $this->submit($finance, $order, '250000.00', 'cash')->assertCreated();
        $cash->assertJsonPath('data.status', 'completed')->assertJsonPath('data.verification_source', 'trusted_cash')->assertJsonPath('data.verified_by', null);
        $this->assertSame('750000.00', (string) $invoice->fresh()->balance_amount);

        $transfer = $this->submit($finance, $order, '100000.00', 'bank_transfer')->assertCreated();
        $transfer->assertJsonPath('data.status', 'pending_verification');
        $this->assertSame('750000.00', (string) $invoice->fresh()->balance_amount);
    }

    public function test_admin_cash_is_not_trusted(): void
    {
        [, $order] = $this->deliveredOrder();
        $this->submit(User::factory()->admin()->create(), $order, '10000.00', 'cash')->assertCreated()->assertJsonPath('data.status', 'pending_verification');
    }

    public function test_rejection_requires_a_reason_keeps_the_record_and_is_terminal(): void
    {
        [, $order, $invoice] = $this->deliveredOrder();
        $maker = User::factory()->admin()->create();
        $checker = User::factory()->admin()->create();
        $id = $this->submit($maker, $order, '300000.00')->assertCreated()->json('data.id');

        $this->act($checker, 'reject', $id, [])->assertUnprocessable();
        $this->act($checker, 'reject', $id, ['reason' => 'no'])->assertUnprocessable();
        $this->act($checker, 'reject', $id, ['reason' => 'Bank statement shows no such transfer'])->assertOk()
            ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.rejection_reason', 'Bank statement shows no such transfer');

        $payment = Payment::findOrFail($id);
        $this->assertSame($checker->id, (int) $payment->rejected_by);
        $this->assertNotNull($payment->rejected_at);
        $this->assertSame('1000000.00', (string) $invoice->fresh()->balance_amount, 'a rejected payment never reduces the balance');
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.rejected', 'entity_id' => (string) $id]);

        // Replay by the same reviewer with the same reason is idempotent; everything else is terminal.
        $this->act($checker, 'reject', $id, ['reason' => 'Bank statement shows no such transfer'])->assertOk();
        $this->act($checker, 'verify', $id)->assertStatus(409);
        $this->act(User::factory()->admin()->create(), 'reverse', $id, ['reason' => 'reverse a rejected one'])->assertStatus(409);

        // A rejected payment can be resubmitted as a NEW record.
        $this->submit($maker, $order, '300000.00')->assertCreated()->assertJsonPath('data.status', 'pending_verification');
        $this->assertSame(2, Payment::count());
    }

    public function test_duplicate_verification_is_prevented_and_same_reviewer_replay_is_idempotent(): void
    {
        [, $order, $invoice] = $this->deliveredOrder();
        $maker = User::factory()->admin()->create();
        $checkerA = User::factory()->admin()->create();
        $checkerB = User::factory()->admin()->create();
        $id = $this->submit($maker, $order, '200000.00')->assertCreated()->json('data.id');

        $this->act($checkerA, 'verify', $id)->assertOk();
        $this->act($checkerA, 'verify', $id)->assertOk();
        $this->act($checkerB, 'verify', $id)->assertStatus(409);

        $this->assertSame('200000.00', (string) $order->fresh()->paid_amount, 'the amount was applied exactly once');
        $this->assertSame('800000.00', (string) $invoice->fresh()->balance_amount);
        $this->assertSame(1, AuditLog::where('action', 'payment.verified')->count());
    }

    public function test_verification_revalidates_the_outstanding_balance(): void
    {
        [, $order, $invoice] = $this->deliveredOrder();
        $maker = User::factory()->admin()->create();
        $checker = User::factory()->admin()->create();
        $first = $this->submit($maker, $order, '600000.00')->assertCreated()->json('data.id');
        $second = $this->submit($maker, $order, '600000.00')->assertCreated()->json('data.id');

        $this->act($checker, 'verify', $first)->assertOk();
        $this->act($checker, 'verify', $second)->assertUnprocessable();

        $this->assertSame('pending_verification', Payment::findOrFail($second)->status);
        $this->assertSame('400000.00', (string) $invoice->fresh()->balance_amount);
    }

    public function test_reversing_one_payment_leaves_the_other_untouched_and_restores_the_balance(): void
    {
        [$outlet, $order, $invoice] = $this->deliveredOrder('1000000.00');
        $maker = User::factory()->admin()->create();
        $checker = User::factory()->admin()->create();
        $paymentA = $this->effective($order, '600000.00', $maker, $checker);
        $paymentB = $this->effective($order, '200000.00', $maker, $checker);
        $this->assertSame('200000.00', (string) $invoice->fresh()->balance_amount);
        $reverser = User::factory()->platformOwner()->create();
        $stockBefore = Product::sum('stock_quantity');

        $this->act($reverser, 'reverse', $paymentA->id, ['reason' => 'Transfer was applied to the wrong invoice', 'idempotency_key' => 'rev-1'])
            ->assertCreated()->assertJsonPath('data.status', 'reversed')->assertJsonPath('data.reversal.invoice_balance_after', '800000.00');

        $this->assertSame('200000.00', (string) $order->fresh()->paid_amount);
        $this->assertSame('800000.00', (string) $invoice->fresh()->balance_amount);
        $this->assertSame('partially_paid', $invoice->fresh()->status);
        $this->assertSame('Partially Paid', $order->fresh()->status);
        $this->assertSame('completed', $paymentB->fresh()->status, 'the other payment stays valid and unchanged');
        $this->assertSame('200000.00', (string) $paymentB->fresh()->amount);
        $this->assertSame('600000.00', (string) $paymentA->fresh()->amount, 'the original amount is never rewritten');

        $reversal = PaymentReversal::where('payment_id', $paymentA->id)->firstOrFail();
        $this->assertSame($reverser->id, (int) $reversal->reversed_by);
        $this->assertSame('200000.00', (string) $reversal->invoice_balance_before);
        $this->assertSame('800000.00', (string) $reversal->invoice_balance_after);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.reversed', 'entity_id' => (string) $paymentA->id, 'user_id' => $reverser->id]);

        // A reversal is not a refund and does not touch fulfilment, stock, or cancellation.
        $this->assertNotSame('Cancelled', $order->fresh()->status);
        $this->assertSame($stockBefore, Product::sum('stock_quantity'));
        $this->assertSame(1, OrderStatusHistory::where('order_id', $order->id)->where('notes', 'Payment reversed')->count());
        $this->assertNotNull($outlet->id);
    }

    public function test_reversing_a_fully_settled_invoice_returns_it_to_unpaid_delivered_and_restores_credit(): void
    {
        [$outlet, $order, $invoice] = $this->deliveredOrder('500000.00');
        $maker = User::factory()->admin()->create();
        $checker = User::factory()->admin()->create();
        $payment = $this->effective($order, '500000.00', $maker, $checker);
        $this->assertSame('Paid', $order->fresh()->status);
        $paidSummary = app(CreditLimitService::class)->summary($outlet);
        $this->assertSame('0.00', $paidSummary['outstanding_balance']);

        $this->act(User::factory()->admin()->create(), 'reverse', $payment->id, ['reason' => 'Payment was recorded for the wrong outlet'])->assertCreated();

        $this->assertSame('Delivered', $order->fresh()->status, 'fulfilment history is preserved: still delivered, balance outstanding');
        $this->assertSame('unpaid', $invoice->fresh()->status);
        $this->assertSame('500000.00', (string) $invoice->fresh()->balance_amount);
        $this->assertSame('500000.00', app(CreditLimitService::class)->summary($outlet)['outstanding_balance'], 'credit exposure is recalculated');
    }

    public function test_duplicate_reversal_is_a_conflict_and_same_actor_replay_is_idempotent(): void
    {
        [, $order] = $this->deliveredOrder();
        $payment = $this->effective($order, '100000.00', User::factory()->admin()->create(), User::factory()->admin()->create());
        $reverser = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();

        $this->act($reverser, 'reverse', $payment->id, ['reason' => 'Duplicate entry', 'idempotency_key' => 'k1'])->assertCreated();
        $this->act($reverser, 'reverse', $payment->id, ['reason' => 'Duplicate entry', 'idempotency_key' => 'k1'])->assertOk();
        $this->act($other, 'reverse', $payment->id, ['reason' => 'Another reason entirely'])->assertStatus(409);

        $this->assertSame(1, PaymentReversal::count());
        $this->assertSame(1, AuditLog::where('action', 'payment.reversed')->count());
    }

    public function test_reversal_authorization_and_maker_checker(): void
    {
        [, $order] = $this->deliveredOrder();
        $maker = User::factory()->admin()->create();
        $verifier = User::factory()->admin()->create();
        $payment = $this->effective($order, '100000.00', $maker, $verifier);

        foreach (['finance', 'outlet', 'sales', 'driver', 'supplier'] as $role) {
            $this->act(User::factory()->{$role}()->create(), 'reverse', $payment->id, ['reason' => 'not allowed here'])->assertForbidden();
            $this->act(User::factory()->{$role}()->create(), 'verify', $payment->id)->assertForbidden();
        }
        $this->act($maker, 'reverse', $payment->id, ['reason' => 'reversing my own payment'])->assertForbidden();
        $this->act($verifier, 'reverse', $payment->id, ['reason' => 'reversing what I verified'])->assertForbidden();
        $this->assertSame('completed', $payment->fresh()->status);
        $this->assertSame(0, PaymentReversal::count());

        $this->act(User::factory()->admin()->create(), 'reverse', $payment->id, [])->assertUnprocessable();
        $this->flushHeaders()->postJson("/api/payments/{$payment->id}/reverse", ['reason' => 'anonymous caller'])->assertUnauthorized();
    }

    public function test_pending_payments_cannot_be_reversed_and_cancelled_orders_block_reversal(): void
    {
        [, $order, $invoice] = $this->deliveredOrder();
        $maker = User::factory()->admin()->create();
        $checker = User::factory()->admin()->create();
        $pending = $this->submit($maker, $order, '50000.00')->assertCreated()->json('data.id');
        $this->act($checker, 'reverse', $pending, ['reason' => 'pending cannot be reversed'])->assertStatus(409);

        $effective = $this->effective($order, '60000.00', $maker, $checker);
        $invoice->forceFill(['status' => Invoice::CANCELLED])->save();
        $this->act(User::factory()->admin()->create(), 'reverse', $effective->id, ['reason' => 'invoice is cancelled'])->assertStatus(409);
        $this->assertSame('completed', $effective->fresh()->status);
    }

    public function test_legacy_applied_payments_keep_their_effect_and_can_be_reversed_by_an_authorized_user(): void
    {
        [$outlet, $order, $invoice] = $this->deliveredOrder('400000.00');
        // A payment as it existed before the lifecycle: completed, every new column NULL.
        $legacy = Payment::create([
            'order_id' => $order->id, 'outlet_id' => $outlet->id, 'amount' => '150000.00', 'payment_method' => 'cash',
            'status' => 'completed', 'idempotency_key' => 'legacy-1', 'receipt_reference' => 'RCT-LEGACY',
        ]);
        app(PaymentService::class)->settle($order->fresh(), $invoice->fresh(), 'legacy sync');

        $this->assertNull($legacy->recorded_by);
        $this->assertNull($legacy->verification_source);
        $this->assertSame('250000.00', (string) $invoice->fresh()->balance_amount, 'a legacy payment stays financially effective');
        $this->assertSame('150000.00', (string) $order->fresh()->paid_amount);

        $this->act(User::factory()->admin()->create(), 'reverse', $legacy->id, ['reason' => 'Legacy entry found to be a duplicate'])->assertCreated();
        $this->assertSame('400000.00', (string) $invoice->fresh()->balance_amount);
        $audit = AuditLog::where('action', 'payment.reversed')->firstOrFail();
        $this->assertSame('legacy', $audit->summary['origin']);
    }

    public function test_dashboard_totals_exclude_pending_rejected_and_reversed_payments(): void
    {
        [, $order] = $this->deliveredOrder('300000.00');
        $maker = User::factory()->admin()->create();
        $checker = User::factory()->admin()->create();
        $this->submit($maker, $order, '100000.00')->assertCreated();                                  // pending
        $rejected = $this->submit($maker, $order, '110000.00')->json('data.id');
        $this->act($checker, 'reject', $rejected, ['reason' => 'not found in bank statement']);       // rejected
        $reversed = $this->effective($order, '120000.00', $maker, $checker);
        $this->act(User::factory()->admin()->create(), 'reverse', $reversed->id, ['reason' => 'posted twice by mistake']); // reversed
        $this->effective($order, '50000.00', $maker, $checker);                                       // the only effective one

        $dashboard = $this->withHeaders($this->headers(User::factory()->admin()->create()))->getJson('/api/analytics/dashboard')->assertOk();

        $this->assertSame('50000.00', $dashboard->json('data.metrics.payments_total'));
    }

    public function test_payment_listing_exposes_lifecycle_state_and_reversal_history(): void
    {
        [$outlet, $order] = $this->deliveredOrder();
        $payment = $this->effective($order, '100000.00', User::factory()->admin()->create(), User::factory()->admin()->create());
        $this->act(User::factory()->admin()->create(), 'reverse', $payment->id, ['reason' => 'Listed after reversal']);

        $rows = $this->withHeaders($this->headers(User::factory()->admin()->create()))->getJson('/api/payments')->assertOk()->json('data');
        $row = collect($rows)->firstWhere('id', $payment->id);

        $this->assertSame('reversed', $row['status']);
        $this->assertSame('Listed after reversal', $row['reversal']['reason']);
        $this->assertSame('reviewer', $row['verification_source']);
        $this->assertNotNull($outlet->id);
    }
}
