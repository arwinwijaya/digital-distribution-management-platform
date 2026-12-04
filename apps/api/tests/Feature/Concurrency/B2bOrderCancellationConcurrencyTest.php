<?php

namespace Tests\Feature\Concurrency;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PaymentConcurrencyHarness;
use Tests\Support\PostgresRaceProbe;
use Tests\TestCase;

/** BD-08 on real PostgreSQL row locks: concurrent cancellations restore stock once; a cancel racing a stock movement loses nothing. */
class B2bOrderCancellationConcurrencyTest extends TestCase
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
            $this->markTestSkipped('PostgreSQL race database is unreachable; skipping B2B cancellation concurrency coverage.');
        }
        $this->harness = new PaymentConcurrencyHarness;
        $this->harness->prepare();
        $fixture = $this->harness->createB2bCancellationFixture();
        $this->harness->startServers();

        return $fixture;
    }

    private function cancelRequest(array $fixture, string $as): array
    {
        return [
            'method' => 'PUT', 'path' => "/api/orders/{$fixture['order']->id}/cancel",
            'token' => $this->harness->loginAs($fixture['users'][$as]->email), 'body' => ['reason' => 'race '.$as],
        ];
    }

    public function test_two_simultaneous_cancellations_restore_the_stock_exactly_once(): void
    {
        $fixture = $this->boot();

        $responses = $this->harness->runConcurrentRequests([$this->cancelRequest($fixture, 'cancel_a'), $this->cancelRequest($fixture, 'cancel_b')]);

        $statuses = array_column($responses, 'status');
        sort($statuses);
        $this->assertSame([200, 409], $statuses, 'one cancellation wins, the other is a conflict');
        $this->assertSame(10, Product::on(self::CONN)->findOrFail($fixture['product']->id)->stock_quantity, '7 + 3 once, never 7 + 6');
        $compensations = StockMovement::on(self::CONN)->where('type', 'order_cancellation')->get();
        $this->assertCount(1, $compensations);
        $this->assertSame($fixture['original_movement_id'], (int) $compensations->first()->reverses_movement_id);
        $this->assertSame('Cancelled', Order::on(self::CONN)->findOrFail($fixture['order']->id)->status);
        $this->assertSame(1, AuditLog::on(self::CONN)->where('action', 'order.cancelled')->count());
    }

    public function test_a_cancellation_racing_a_stock_in_keeps_the_ledger_and_the_balance_consistent(): void
    {
        $fixture = $this->boot();
        $stockIn = [
            'method' => 'POST', 'path' => '/api/admin/stock-movements',
            'token' => $this->harness->loginAs($fixture['users']['stocker']->email),
            'body' => ['product_id' => $fixture['product']->id, 'type' => 'stock_in', 'quantity' => 5, 'reason' => 'race stock in', 'idempotency_key' => 'race-stock-in-1'],
        ];

        $responses = $this->harness->runConcurrentRequests([$this->cancelRequest($fixture, 'cancel_a'), $stockIn]);

        $this->assertSame([200, 201], array_column($responses, 'status'));
        $product = Product::on(self::CONN)->findOrFail($fixture['product']->id);
        $this->assertSame(15, $product->stock_quantity, '7 + 3 restored + 5 received, no lost update');
        $movements = StockMovement::on(self::CONN)->where('product_id', $product->id)->orderBy('id')->get();
        $this->assertSame(7 + (int) $movements->where('id', '>', $fixture['original_movement_id'])->sum('quantity_change'), $product->stock_quantity);
        $this->assertSame($product->stock_quantity, (int) $movements->last()->balance_after, 'last ledger balance equals the stock of record');
    }
}
