<?php

namespace Tests\Feature\Concurrency;

use App\Models\Delivery;
use App\Models\Order;
use App\Models\PosRefund;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PaymentConcurrencyHarness;
use Tests\Support\PostgresRaceProbe;
use Tests\TestCase;

/** Real-PostgreSQL races on a POS delivery order: refund vs delivery progress, and duplicate completion. */
class PosDeliveryConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private const CONN = PaymentConcurrencyHarness::CONNECTION;

    private ?PaymentConcurrencyHarness $harness = null;

    protected function tearDown(): void
    {
        $this->harness?->close();
        parent::tearDown();
    }

    private function boot(): array
    {
        if (! PostgresRaceProbe::isAvailable()) {
            $this->markTestSkipped('PostgreSQL race database is unreachable; skipping POS delivery concurrency coverage.');
        }
        $this->harness = new PaymentConcurrencyHarness;
        $this->harness->prepare();
        $fixture = $this->harness->createPosDeliveryFixture();
        $this->harness->startServers();

        return $fixture;
    }

    private function refund(array $fixture, string $as): array
    {
        return [
            'method' => 'POST', 'path' => "/api/pos/transactions/{$fixture['order']->id}/refund",
            'token' => $this->harness->loginAs($fixture['users'][$as]->email),
            'body' => ['reason' => 'Salah barang', 'reference' => 'Tunai kembali', 'idempotency_key' => 'race-'.$as, 'items' => [['order_item_id' => $fixture['item']->id, 'quantity_restocked' => 2]]],
        ];
    }

    private function progress(array $fixture, string $status, array $extra = []): array
    {
        return [
            'method' => 'PATCH', 'path' => "/api/deliveries/{$fixture['delivery']->id}/status",
            'token' => $this->harness->loginAs($fixture['users']['refund_b']->email), 'body' => ['status' => $status] + $extra,
        ];
    }

    public function test_a_refund_and_starting_the_delivery_never_both_succeed(): void
    {
        $fixture = $this->boot();

        $responses = $this->harness->runConcurrentRequests([$this->refund($fixture, 'refund_a'), $this->progress($fixture, 'in_progress')]);

        [$refund, $start] = array_column($responses, 'status');
        $refunded = PosRefund::on(self::CONN)->count();
        $status = Delivery::on(self::CONN)->findOrFail($fixture['delivery']->id)->status;
        $this->assertTrue(
            ($refund === 201 && $start === 409 && $refunded === 1 && $status === 'assigned')
            || ($refund === 409 && $start === 200 && $refunded === 0 && $status === 'in_progress'),
            "inconsistent outcome: refund={$refund} start={$start} refunds={$refunded} delivery={$status}",
        );
        $stock = Product::on(self::CONN)->findOrFail($fixture['product']->id)->stock_quantity;
        $this->assertSame($refunded === 1 ? 9 : 7, $stock);
        $this->assertSame($refunded, StockMovement::on(self::CONN)->where('type', 'pos_refund')->count());
        $this->assertSame('Paid', Order::on(self::CONN)->findOrFail($fixture['order']->id)->status);
    }

    public function test_two_simultaneous_completions_complete_once_and_leave_the_order_paid(): void
    {
        $fixture = $this->boot();
        $start = $this->harness->runConcurrentRequests([$this->progress($fixture, 'in_progress'), $this->progress($fixture, 'in_progress')]);
        $this->assertSame([200, 422], collect(array_column($start, 'status'))->sort()->values()->all());

        $done = ['recipient_name' => 'Ibu Sari', 'proof_of_delivery_url' => 'https://example.com/p.jpg'];
        $responses = $this->harness->runConcurrentRequests([$this->progress($fixture, 'delivered', $done), $this->progress($fixture, 'delivered', $done)]);

        $this->assertSame([200, 422], collect(array_column($responses, 'status'))->sort()->values()->all());
        $this->assertSame('delivered', Delivery::on(self::CONN)->findOrFail($fixture['delivery']->id)->status);
        $this->assertSame('Paid', Order::on(self::CONN)->findOrFail($fixture['order']->id)->status);
        $this->assertSame(7, Product::on(self::CONN)->findOrFail($fixture['product']->id)->stock_quantity, 'delivery never touches stock');
    }
}
