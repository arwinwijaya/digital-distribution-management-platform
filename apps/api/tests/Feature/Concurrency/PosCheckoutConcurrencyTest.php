<?php

namespace Tests\Feature\Concurrency;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PosBuyerDetail;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PaymentConcurrencyHarness;
use Tests\Support\PostgresRaceProbe;
use Tests\TestCase;

/**
 * Real-PostgreSQL races for POS CHECKOUT (Phase 2 scenarios 1-4 and 8): two simultaneous requests against two
 * independent PHP servers sharing one database. Each test asserts the business invariants, not just status codes:
 * no duplicate order/invoice/payment/stock movement, stock never negative, and no partial writes from the loser.
 */
class PosCheckoutConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private const CONN = PaymentConcurrencyHarness::CONNECTION;

    private ?PaymentConcurrencyHarness $harness = null;

    protected function tearDown(): void
    {
        $this->harness?->close();
        parent::tearDown();
    }

    /** @return array{product: Product, seller: Outlet, users: array<string, User>} */
    private function boot(int $stock, string $price = '5000.00'): array
    {
        if (! PostgresRaceProbe::isAvailable()) {
            $this->markTestSkipped('PostgreSQL race database is unreachable; skipping POS checkout concurrency coverage.');
        }
        $this->harness = new PaymentConcurrencyHarness;
        $this->harness->prepare();
        $fixture = $this->harness->createPosCheckoutFixture($stock, $price);
        $this->harness->startServers();

        return $fixture;
    }

    /** @return array<string, mixed> */
    private function checkoutBody(Product $product, int $quantity, string $key, array $extra = []): array
    {
        $total = number_format((float) $product->price * $quantity, 2, '.', '');

        return array_merge([
            'items' => [['product_id' => $product->id, 'quantity' => $quantity]],
            'payment_method' => 'cash', 'amount_received' => $total, 'fulfillment' => 'handover', 'idempotency_key' => $key,
        ], $extra);
    }

    /** @return array{method: string, path: string, token: string, body: array<string, mixed>} */
    private function checkoutRequest(array $fixture, string $as, array $body): array
    {
        return ['method' => 'POST', 'path' => '/api/pos/checkout', 'token' => $this->harness->loginAs($fixture['users'][$as]->email), 'body' => $body];
    }

    /** @param array<int, array{status: int}> $responses @return list<int> */
    private function statuses(array $responses): array
    {
        $statuses = array_column($responses, 'status');
        sort($statuses);

        return $statuses;
    }

    /** Ledger/aggregate invariants that must hold after any race, whatever the winner. */
    private function assertConsistent(Product $product, int $expectedSales): void
    {
        $stock = (int) Product::on(self::CONN)->findOrFail($product->id)->stock_quantity;
        $this->assertGreaterThanOrEqual(0, $stock, 'stock never goes negative');
        $this->assertSame($expectedSales, Order::on(self::CONN)->where('source', 'pos')->count(), 'orders');
        $this->assertSame($expectedSales, Invoice::on(self::CONN)->where('source', 'pos')->count(), 'invoices');
        $this->assertSame($expectedSales, Payment::on(self::CONN)->count(), 'payments');
        $this->assertSame($expectedSales, StockMovement::on(self::CONN)->where('type', 'pos_sale')->count(), 'pos_sale stock movements');
        $this->assertSame($expectedSales, AuditLog::on(self::CONN)->where('action', 'pos.checkout')->count(), 'audit records');
        $last = StockMovement::on(self::CONN)->where('product_id', $product->id)->orderByDesc('id')->first();
        if ($last) {
            $this->assertSame($stock, (int) $last->balance_after, 'the ledger balance equals the product stock');
        }
    }

    // Scenario 1
    public function test_two_checkouts_for_the_last_units_sell_only_what_exists(): void
    {
        $fixture = $this->boot(3);

        $responses = $this->harness->runConcurrentRequests([
            $this->checkoutRequest($fixture, 'cashier_a', $this->checkoutBody($fixture['product'], 2, 'last-a')),
            $this->checkoutRequest($fixture, 'cashier_b', $this->checkoutBody($fixture['product'], 2, 'last-b')),
        ]);

        $this->assertSame([201, 422], $this->statuses($responses), 'one sale wins, the other is refused for stock');
        $this->assertSame(1, (int) Product::on(self::CONN)->findOrFail($fixture['product']->id)->stock_quantity, '3 - 2, never 3 - 4');
        $this->assertConsistent($fixture['product'], 1);
    }

    // Scenario 2
    public function test_concurrent_checkout_with_the_same_key_creates_one_sale(): void
    {
        $fixture = $this->boot(10);
        $body = $this->checkoutBody($fixture['product'], 2, 'same-key');

        $responses = $this->harness->runConcurrentRequests([
            $this->checkoutRequest($fixture, 'cashier_a', $body),
            $this->checkoutRequest($fixture, 'cashier_a', $body),
        ]);

        $this->assertSame([200, 201], $this->statuses($responses), 'one creates, the other replays the same receipt');
        $this->assertSame($responses[0]['json']['data']['order_id'], $responses[1]['json']['data']['order_id'], 'both callers get the same order');
        $this->assertSame(8, (int) Product::on(self::CONN)->findOrFail($fixture['product']->id)->stock_quantity, 'stock is deducted once');
        $this->assertConsistent($fixture['product'], 1);
    }

    // Scenario 3
    public function test_the_same_key_with_a_different_payload_is_never_replayed_as_the_other_request(): void
    {
        $fixture = $this->boot(10);

        $responses = $this->harness->runConcurrentRequests([
            $this->checkoutRequest($fixture, 'cashier_a', $this->checkoutBody($fixture['product'], 1, 'diff-key')),
            $this->checkoutRequest($fixture, 'cashier_a', $this->checkoutBody($fixture['product'], 2, 'diff-key')),
        ]);

        $this->assertSame([201, 422], $this->statuses($responses), 'the loser must be an idempotency conflict, not a 200 replay of a different request');
        $winner = collect($responses)->firstWhere('status', 201);
        $this->assertSame(
            (int) $winner['json']['data']['items'][0]['quantity'],
            10 - (int) Product::on(self::CONN)->findOrFail($fixture['product']->id)->stock_quantity,
            'stock reflects exactly the winning payload',
        );
        $this->assertConsistent($fixture['product'], 1);
    }

    // Scenario 4
    public function test_a_non_cash_verification_reference_cannot_back_two_sales(): void
    {
        $fixture = $this->boot(10);
        $extra = ['payment_method' => 'bank_transfer', 'verification_reference' => 'TRX-DUP-0001'];

        $responses = $this->harness->runConcurrentRequests([
            $this->checkoutRequest($fixture, 'cashier_a', $this->checkoutBody($fixture['product'], 1, 'ref-a', $extra)),
            $this->checkoutRequest($fixture, 'cashier_b', $this->checkoutBody($fixture['product'], 1, 'ref-b', $extra)),
        ]);

        $this->assertSame([201, 422], $this->statuses($responses), 'one sale takes the reference, the other is refused');
        $this->assertSame(1, Payment::on(self::CONN)->where('verification_reference', 'TRX-DUP-0001')->count());
        $this->assertSame(9, (int) Product::on(self::CONN)->findOrFail($fixture['product']->id)->stock_quantity);
        $this->assertConsistent($fixture['product'], 1);
    }

    // Scenario 8
    public function test_a_stock_adjustment_racing_a_checkout_never_oversells(): void
    {
        $fixture = $this->boot(2);

        $adjust = [
            'method' => 'POST', 'path' => '/api/admin/stock-movements',
            'token' => $this->harness->loginAs($fixture['users']['cashier_b']->email),
            'body' => ['product_id' => $fixture['product']->id, 'type' => 'stock_out', 'quantity' => 2, 'reason' => 'Barang rusak', 'idempotency_key' => 'adj-race'],
        ];
        $responses = $this->harness->runConcurrentRequests([
            $this->checkoutRequest($fixture, 'cashier_a', $this->checkoutBody($fixture['product'], 2, 'adj-sale')),
            $adjust,
        ]);

        $statuses = $this->statuses($responses);
        $this->assertSame([201, 422], $statuses, 'with 2 units, only one of {sale of 2, write-off of 2} can succeed');
        $this->assertSame(0, (int) Product::on(self::CONN)->findOrFail($fixture['product']->id)->stock_quantity);

        $sales = Order::on(self::CONN)->where('source', 'pos')->count();
        $writeOffs = StockMovement::on(self::CONN)->where('type', 'stock_out')->count();
        $this->assertSame(1, $sales + $writeOffs, 'exactly one of the two competing stock consumers committed');
        $this->assertSame(1, StockMovement::on(self::CONN)->where('product_id', $fixture['product']->id)->count(), 'exactly one ledger row, no partial write from the loser');
        $this->assertSame($sales, Invoice::on(self::CONN)->where('source', 'pos')->count());
        $this->assertSame($sales, Payment::on(self::CONN)->count());
    }

    // D3 on PostgreSQL: metadata is written atomically with the sale and only once.
    public function test_concurrent_identical_walk_in_checkout_writes_one_buyer_detail_row(): void
    {
        $fixture = $this->boot(10);
        $body = $this->checkoutBody($fixture['product'], 1, 'walk-in-race', ['walk_in_name' => 'Budi', 'walk_in_phone' => '081234567890']);

        $responses = $this->harness->runConcurrentRequests([
            $this->checkoutRequest($fixture, 'cashier_a', $body),
            $this->checkoutRequest($fixture, 'cashier_a', $body),
        ]);

        $this->assertSame([200, 201], $this->statuses($responses));
        $this->assertSame(1, PosBuyerDetail::on(self::CONN)->count(), 'one metadata row per sale');
        $this->assertConsistent($fixture['product'], 1);
    }
}
