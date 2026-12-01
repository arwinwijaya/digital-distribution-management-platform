<?php

namespace Tests\Feature\Concurrency;

use App\Models\AuditLog;
use App\Models\PosRefund;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PaymentConcurrencyHarness;
use Tests\Support\PostgresRaceProbe;
use Tests\TestCase;

/** Real-PostgreSQL race for the POS full refund: two simultaneous refunds, exactly one wins, stock is restocked once. */
class PosRefundConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private const CONN = PaymentConcurrencyHarness::CONNECTION;

    private ?PaymentConcurrencyHarness $harness = null;

    protected function tearDown(): void
    {
        $this->harness?->close();
        parent::tearDown();
    }

    /** @return array<int, array{status: int}> */
    private function race(array $fixture, array $first, array $second): array
    {
        $request = fn (string $as, array $body) => [
            'method' => 'POST', 'path' => "/api/pos/transactions/{$fixture['order']->id}/refund",
            'token' => $this->harness->loginAs($fixture['users'][$as]->email), 'body' => $body,
        ];

        return $this->harness->runConcurrentRequests([$request(...$first), $request(...$second)]);
    }

    private function body(array $fixture, string $key, int $restock = 2): array
    {
        return [
            'reason' => 'Salah barang', 'reference' => 'Tunai dikembalikan', 'idempotency_key' => $key,
            'items' => [['order_item_id' => $fixture['item']->id, 'quantity_restocked' => $restock]],
        ];
    }

    private function boot(): array
    {
        if (! PostgresRaceProbe::isAvailable()) {
            $this->markTestSkipped('PostgreSQL race database is unreachable; skipping POS refund concurrency coverage.');
        }
        $this->harness = new PaymentConcurrencyHarness;
        $this->harness->prepare();
        $fixture = $this->harness->createPosSaleFixture();
        $this->harness->startServers();

        return $fixture;
    }

    public function test_two_different_refund_requests_for_one_sale_create_one_refund_and_one_restock(): void
    {
        $fixture = $this->boot();

        $responses = $this->race($fixture, ['refund_a', $this->body($fixture, 'race-key-a')], ['refund_b', $this->body($fixture, 'race-key-b')]);

        $statuses = array_column($responses, 'status');
        sort($statuses);
        $this->assertSame([201, 409], $statuses, 'exactly one refund wins; the other is a conflict');
        $this->assertSame(1, PosRefund::on(self::CONN)->count());
        $this->assertSame(1, StockMovement::on(self::CONN)->where('type', 'pos_refund')->count(), 'stock is restocked once');
        $this->assertSame(9, Product::on(self::CONN)->findOrFail($fixture['product']->id)->stock_quantity, '7 + 2 returned, never 7 + 4');
        $this->assertSame(1, AuditLog::on(self::CONN)->where('action', 'pos.refund')->count());
    }

    public function test_a_retried_refund_with_the_same_key_is_replayed_without_a_second_restock(): void
    {
        $fixture = $this->boot();
        $body = $this->body($fixture, 'race-retry');

        $responses = $this->race($fixture, ['refund_a', $body], ['refund_a', $body]);

        $statuses = array_column($responses, 'status');
        sort($statuses);
        $this->assertSame([200, 201], $statuses);
        $this->assertSame(1, PosRefund::on(self::CONN)->count());
        $this->assertSame(9, Product::on(self::CONN)->findOrFail($fixture['product']->id)->stock_quantity);
    }
}
