<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\PosRefund;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FIN-1: collections are reported on their financial effective date (verification), reversals in their own period,
 * and a POS refund restates the original period (D8). Day boundaries are calendar days in APP_TIMEZONE.
 */
class FinancialReportingDatesTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private ?Outlet $seller = null;

    private function dashboard(string $start, string $end): array
    {
        $admin = User::factory()->admin()->create();
        $response = $this->withHeader('Authorization', 'Bearer '.app(AuthService::class)->createToken($admin)['token'])
            ->getJson("/api/analytics/dashboard?start_date={$start}&end_date={$end}&group=daily")->assertOk();

        return $response->json('data');
    }

    private function payments(string $start, string $end): string
    {
        return $this->dashboard($start, $end)['metrics']['payments_total'];
    }

    private function order(string $createdAt, string $total = '100000.00', string $status = 'Paid', string $source = 'b2b', ?Outlet $outlet = null): Order
    {
        $order = Order::create([
            'order_id' => 'ORD-FR-'.(++$this->seq), 'outlet_id' => ($outlet ?? Outlet::factory()->create())->id, 'status' => $status,
            'total_amount' => $total, 'paid_amount' => 0, 'idempotency_key' => 'fr-'.$this->seq,
        ]);
        $order->forceFill(['source' => $source, 'created_at' => $createdAt, 'updated_at' => $createdAt])->save();

        return $order;
    }

    private function payment(Order $order, string $amount, string $status, ?string $createdAt, ?string $verifiedAt, ?string $source = null): Payment
    {
        $payment = Payment::create([
            'order_id' => $order->id, 'outlet_id' => $order->outlet_id, 'amount' => $amount, 'payment_method' => 'bank_transfer',
            'status' => $status, 'idempotency_key' => 'frp-'.(++$this->seq), 'verification_source' => $source,
        ]);
        $payment->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt, 'verified_at' => $verifiedAt])->save();

        return $payment;
    }

    public function test_a_payment_counts_on_its_verification_date_not_its_submission_date(): void
    {
        $order = $this->order('2026-11-20 09:00:00');
        $this->payment($order, '40000.00', 'completed', '2026-11-30 10:00:00', '2026-12-02 15:00:00', 'reviewer');

        $this->assertSame('0.00', $this->payments('2026-11-01', '2026-11-30'), 'submitted in November but not effective until December');
        $this->assertSame('40000.00', $this->payments('2026-12-01', '2026-12-31'));
        $this->assertSame('40000.00', $this->payments('2026-11-01', '2026-12-31'), 'counted exactly once across both periods');
    }

    public function test_month_and_year_boundaries_use_local_calendar_days(): void
    {
        $order = $this->order('2026-12-15 09:00:00');
        $this->payment($order, '10000.00', 'completed', '2026-12-31 22:00:00', '2026-12-31 23:59:59', 'reviewer');
        $this->payment($order, '20000.00', 'completed', '2026-12-31 22:00:00', '2027-01-01 00:00:00', 'reviewer');

        $this->assertSame('10000.00', $this->payments('2026-12-01', '2026-12-31'));
        $this->assertSame('20000.00', $this->payments('2027-01-01', '2027-01-31'));
        $trend = collect($this->dashboard('2026-12-30', '2027-01-02')['sales_trends'])->keyBy('period');
        $this->assertSame('10000.00', $trend['2026-12-31']['payments_total']);
        $this->assertSame('20000.00', $trend['2027-01-01']['payments_total']);
    }

    public function test_pending_and_rejected_payments_are_never_collections(): void
    {
        $order = $this->order('2026-11-20 09:00:00');
        $this->payment($order, '30000.00', 'pending_verification', '2026-11-25 10:00:00', null);
        $this->payment($order, '40000.00', 'rejected', '2026-11-25 10:00:00', null);

        $this->assertSame('0.00', $this->payments('2026-11-01', '2026-12-31'));
    }

    public function test_legacy_and_trusted_cash_payments_keep_their_recording_date(): void
    {
        $order = $this->order('2026-11-20 09:00:00');
        $this->payment($order, '15000.00', 'completed', '2026-11-22 10:00:00', null);                                // applied before the lifecycle: no metadata
        $this->payment($order, '25000.00', 'completed', '2026-11-23 10:00:00', '2026-11-23 10:00:00', 'trusted_cash');

        $this->assertSame('40000.00', $this->payments('2026-11-01', '2026-11-30'));
        $this->assertSame('0.00', $this->payments('2026-12-01', '2026-12-31'));
    }

    public function test_a_reversal_keeps_the_original_collection_and_posts_an_adjustment_in_its_own_period(): void
    {
        $order = $this->order('2026-11-10 09:00:00');
        $payment = $this->payment($order, '60000.00', 'reversed', '2026-11-15 10:00:00', '2026-11-15 10:00:00', 'reviewer');
        $reversal = PaymentReversal::create(['payment_id' => $payment->id, 'reversed_by' => User::factory()->admin()->create()->id, 'reason' => 'Salah invoice', 'amount' => '60000.00']);
        $reversal->forceFill(['created_at' => '2026-12-03 11:00:00'])->save();

        $this->assertSame('60000.00', $this->payments('2026-11-01', '2026-11-30'), 'history is not erased: it was collected in November');
        $this->assertSame('-60000.00', $this->payments('2026-12-01', '2026-12-31'), 'the correction is reported when it happened');
        $this->assertSame('0.00', $this->payments('2026-11-01', '2026-12-31'), 'cumulative net equals what is effective now');
        $trend = collect($this->dashboard('2026-11-14', '2026-12-04')['sales_trends'])->keyBy('period');
        $this->assertSame('60000.00', $trend['2026-11-15']['payments_total']);
        $this->assertSame('-60000.00', $trend['2026-12-03']['payments_total']);
    }

    public function test_cumulative_net_collections_reconcile_with_effective_payments_and_order_balances(): void
    {
        $order = $this->order('2026-10-01 09:00:00', '200000.00', 'Partially Paid');
        $this->payment($order, '80000.00', 'completed', '2026-10-05 10:00:00', '2026-10-06 10:00:00', 'reviewer');
        $reversed = $this->payment($order, '50000.00', 'reversed', '2026-10-07 10:00:00', '2026-10-08 10:00:00', 'reviewer');
        PaymentReversal::create(['payment_id' => $reversed->id, 'reversed_by' => User::factory()->admin()->create()->id, 'reason' => 'Duplikat', 'amount' => '50000.00'])
            ->forceFill(['created_at' => '2026-11-02 10:00:00'])->save();
        $this->payment($order, '20000.00', 'completed', '2026-11-20 10:00:00', '2026-11-21 10:00:00', 'trusted_cash');
        $order->forceFill(['paid_amount' => '100000.00'])->save();

        $effective = (float) Payment::where('status', 'completed')->sum('amount');
        $this->assertSame(100000.0, $effective);
        $this->assertSame('100000.00', $this->payments('2026-09-01', '2026-12-31'));
        $this->assertSame((string) number_format($effective, 2, '.', ''), $this->payments('2026-09-01', '2026-12-31'));
        $this->assertSame((float) $order->fresh()->paid_amount, $effective, 'net collections equal the order paid amount that invoice balances derive from');
    }

    public function test_a_refunded_pos_sale_is_removed_from_its_original_period_and_never_goes_negative_later(): void
    {
        $seller = Outlet::factory()->create();
        $seller->is_pos_seller = true;
        $seller->save();
        $kept = $this->order('2026-11-29 10:00:00', '50000.00', 'Paid', 'pos', $seller);
        $refunded = $this->order('2026-11-29 11:00:00', '90000.00', 'Paid', 'pos', $seller);
        $this->payment($kept, '50000.00', 'completed', '2026-11-29 10:00:00', '2026-11-29 10:00:00', 'trusted_cash');
        $refundedPayment = $this->payment($refunded, '90000.00', 'completed', '2026-11-29 11:00:00', '2026-11-29 11:00:00', 'trusted_cash');

        $before = $this->dashboard('2026-11-01', '2026-11-30')['metrics'];
        $this->assertSame('140000.00', $before['sales_total']);
        $this->assertSame('140000.00', $before['payments_total']);

        PosRefund::create([
            'order_id' => $refunded->id, 'payment_id' => $refundedPayment->id, 'amount' => '90000.00', 'payment_method' => 'bank_transfer',
            'reason' => 'Salah barang', 'reference' => 'REF-1', 'idempotency_key' => 'fr-refund', 'payload_hash' => 'h',
        ])->forceFill(['created_at' => '2026-12-02 09:00:00'])->save();

        $november = $this->dashboard('2026-11-01', '2026-11-30')['metrics'];
        $this->assertSame('50000.00', $november['sales_total'], 'November no longer includes the refunded sale');
        $this->assertSame('50000.00', $november['payments_total']);
        $december = $this->dashboard('2026-12-01', '2026-12-31')['metrics'];
        $this->assertSame('0.00', $december['sales_total'], 'no negative sales in the refund month');
        $this->assertSame('0.00', $december['payments_total']);
        $this->assertSame(1, $this->dashboard('2026-11-01', '2026-11-30')['metrics']['orders_total']);
    }

    private function posSale(string $at, string $total, ?string $refundedAt = null): Order
    {
        $this->seller ??= tap(Outlet::factory()->create(), fn (Outlet $outlet) => $outlet->forceFill(['is_pos_seller' => true])->save());
        $order = $this->order($at, $total, 'Paid', 'pos', $this->seller);
        $payment = $this->payment($order, $total, 'completed', $at, $at, 'trusted_cash');
        if ($refundedAt !== null) {
            PosRefund::create([
                'order_id' => $order->id, 'payment_id' => $payment->id, 'amount' => $total, 'payment_method' => 'bank_transfer',
                'reason' => 'Salah barang', 'reference' => 'REF-'.$this->seq, 'idempotency_key' => 'fr-refund-'.$this->seq, 'payload_hash' => 'h',
            ])->forceFill(['created_at' => $refundedAt])->save();
        }

        return $order;
    }

    public function test_a_sale_and_refund_on_the_same_day_leave_that_day_empty(): void
    {
        $this->posSale('2026-12-10 09:00:00', '60000.00', '2026-12-10 15:00:00');
        $this->posSale('2026-12-10 10:00:00', '40000.00');

        $metrics = $this->dashboard('2026-12-10', '2026-12-10')['metrics'];

        $this->assertSame('40000.00', $metrics['sales_total']);
        $this->assertSame('40000.00', $metrics['payments_total']);
    }

    public function test_a_sale_in_one_year_refunded_in_the_next_restates_only_the_original_year(): void
    {
        $this->posSale('2026-12-31 20:00:00', '90000.00', '2027-01-02 09:00:00');

        $this->assertSame('0.00', $this->dashboard('2026-12-01', '2026-12-31')['metrics']['sales_total']);
        $this->assertSame('0.00', $this->dashboard('2027-01-01', '2027-01-31')['metrics']['sales_total'], 'the refund month never shows a negative sale');
        $this->assertSame('0.00', $this->dashboard('2026-12-01', '2027-01-31')['metrics']['payments_total']);
    }

    public function test_the_local_midnight_boundary_decides_the_day_of_a_sale_and_a_refund_one_second_apart(): void
    {
        // Timestamps are application-calendar (Asia/Jakarta) values: one second apart straddles the year.
        $this->posSale('2026-12-31 23:59:59', '30000.00');
        $this->posSale('2027-01-01 00:00:00', '70000.00');
        $this->posSale('2027-01-01 00:00:01', '20000.00', '2027-01-01 00:00:02');

        $this->assertSame('30000.00', $this->dashboard('2026-12-01', '2026-12-31')['metrics']['payments_total']);
        $this->assertSame('70000.00', $this->dashboard('2027-01-01', '2027-01-31')['metrics']['payments_total']);
    }

    public function test_reported_collections_reconcile_with_the_underlying_effective_payments(): void
    {
        $b2b = $this->order('2026-12-05 09:00:00', '100000.00', 'Partially Paid');
        $this->payment($b2b, '30000.00', 'completed', '2026-12-05 10:00:00', '2026-12-06 10:00:00', 'reviewer');
        $this->payment($b2b, '20000.00', 'pending_verification', '2026-12-07 10:00:00', null);
        $this->payment($b2b, '10000.00', 'rejected', '2026-12-07 11:00:00', null);
        $this->posSale('2026-12-08 09:00:00', '105000.00');
        $this->posSale('2026-12-09 09:00:00', '50000.00', '2026-12-12 09:00:00');

        $reported = $this->dashboard('2026-12-01', '2026-12-31')['metrics']['payments_total'];
        $raw = Payment::query()->where('status', 'completed')
            ->whereNotIn('order_id', PosRefund::query()->select('order_id'))->sum('amount');

        $this->assertSame(number_format((float) $raw, 2, '.', ''), $reported);
        $this->assertSame('135000.00', $reported, '30k verified B2B + 105k POS delivery sale incl. fee; pending, rejected and refunded excluded');
    }
}
