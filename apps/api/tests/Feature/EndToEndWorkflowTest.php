<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Delivery;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PosRefund;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * QA-3: whole business workflows chained through the public API on an isolated database (no mocks of our own services):
 * product and stock, POS pickup, POS non-cash delivery, failed delivery with returned goods and refund, B2B order to
 * payment lifecycle, security checks, and reconciliation with the dashboard and audit trail.
 */
class EndToEndWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pos.writes_enabled' => true]);
        $seller = Outlet::factory()->create();
        $seller->is_pos_seller = true;
        $seller->save();
        DB::table('pos_seller_outlets')->insert(['outlet_id' => $seller->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->admin = User::factory()->admin()->create();
        $this->owner = User::factory()->create(['role' => 'platform_owner']);
        $this->driver = User::factory()->driver()->create();
    }

    private function as(User $user): static
    {
        return $this->withHeader('Authorization', 'Bearer '.app(AuthService::class)->createToken($user)['token']);
    }

    private function item(Order $order): int
    {
        return (int) DB::table('order_items')->where('order_id', $order->id)->value('id');
    }

    public function test_product_and_stock_to_pos_pickup_to_reporting(): void
    {
        // Scenario A: product with a leading-zero barcode, stock in, lookup, admin visibility, public confidentiality.
        $created = $this->as($this->admin)->postJson('/api/admin/products', ['name' => 'Teh Botol', 'sku' => 'TEH-E2E', 'barcode' => '000705662', 'price' => 30000, 'stock_quantity' => 0])->assertCreated();
        $productId = $created->json('data.id') ?? Product::where('sku', 'TEH-E2E')->value('id');
        $this->as($this->admin)->postJson('/api/admin/stock-movements', ['product_id' => $productId, 'type' => 'stock_in', 'quantity' => 10, 'reason' => 'Penerimaan awal', 'idempotency_key' => 'e2e-in-1'])->assertCreated();
        $this->as($this->admin)->getJson('/api/pos/lookup?code=000705662')->assertOk()->assertJsonPath('data.product.barcode', '000705662');
        $this->as($this->admin)->getJson('/api/admin/products')->assertOk();
        $public = $this->as(User::factory()->outlet()->create())->getJson('/api/products')->assertOk();
        $this->assertStringNotContainsString('000705662', $public->getContent(), 'the POS barcode is not in general payloads');

        // Scenario B: cash pickup, server total, stock, invoice, audit, dashboard.
        $sale = $this->as($this->admin)->postJson('/api/pos/checkout', [
            'items' => [['product_id' => $productId, 'quantity' => 3]], 'payment_method' => 'cash', 'amount_received' => '100000.00',
            'fulfillment' => 'pickup', 'idempotency_key' => 'e2e-pickup',
        ])->assertCreated();
        $sale->assertJsonPath('data.total', '90000.00')->assertJsonPath('data.change', '10000.00')->assertJsonPath('data.invoice_status', 'paid');
        $this->assertSame(7, Product::findOrFail($productId)->stock_quantity);
        $this->assertSame(1, AuditLog::where('action', 'pos.checkout')->count());
        $metrics = $this->as($this->admin)->getJson('/api/analytics/dashboard?start_date='.now()->subDay()->toDateString().'&end_date='.now()->addDay()->toDateString())->assertOk()->json('data.metrics');
        $this->assertSame('90000.00', $metrics['payments_total']);
    }

    public function test_pos_non_cash_delivery_then_failed_delivery_return_and_refund(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 10, 'price' => 30000]);
        $this->as($this->admin)->patchJson('/api/admin/settings', ['pos_delivery_fee_mode' => 'fixed', 'pos_delivery_fee_amount' => '15000'])->assertOk();

        // Scenario C: non-cash delivery covers the fee (D6), driver assigned by an admin, delivered, paid status intact.
        $details = ['recipient_name' => 'Ibu Sari', 'phone' => '081234567', 'address' => 'Jl. Melati 5, Bandung'];
        $this->as($this->admin)->postJson('/api/pos/checkout', [
            'items' => [['product_id' => $product->id, 'quantity' => 3]], 'payment_method' => 'bank_transfer', 'verification_reference' => 'BNK-E2E-1',
            'amount_received' => '105000.00', 'fulfillment' => 'delivery', 'delivery' => $details, 'idempotency_key' => 'e2e-delivery',
        ])->assertCreated()->assertJsonPath('data.total', '105000.00');
        $first = Order::where('source', 'pos')->latest('id')->firstOrFail();
        $stockAfterSale = $product->fresh()->stock_quantity;
        $this->assertSame(7, $stockAfterSale);

        $delivery = Delivery::findOrFail($this->as($this->admin)->postJson('/api/deliveries', ['order_id' => $first->id, 'driver_id' => $this->driver->id])->assertCreated()->json('data.id'));
        $this->as($this->driver)->patchJson("/api/deliveries/{$delivery->id}/status", ['status' => 'in_progress'])->assertOk();
        $this->as($this->driver)->patchJson("/api/deliveries/{$delivery->id}/status", ['status' => 'delivered', 'recipient_name' => 'Ibu Sari', 'proof_of_delivery_url' => 'https://example.com/p.jpg'])->assertOk();
        $this->assertSame('Paid', $first->fresh()->status);
        $this->assertSame('completed', Payment::where('order_id', $first->id)->sole()->status);
        $this->assertSame($stockAfterSale, $product->fresh()->stock_quantity, 'stock deducted once');

        // Scenario D: second sale, failed delivery, returned goods, authorized full refund, restock only saleable units once.
        $this->as($this->admin)->postJson('/api/pos/checkout', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]], 'payment_method' => 'cash', 'amount_received' => '75000.00',
            'fulfillment' => 'delivery', 'delivery' => $details, 'idempotency_key' => 'e2e-failed',
        ])->assertCreated()->assertJsonPath('data.total', '75000.00');
        $second = Order::where('source', 'pos')->latest('id')->firstOrFail();
        $line = $this->item($second);
        $failed = Delivery::findOrFail($this->as($this->admin)->postJson('/api/deliveries', ['order_id' => $second->id, 'driver_id' => $this->driver->id])->json('data.id'));
        $this->as($this->driver)->patchJson("/api/deliveries/{$failed->id}/status", ['status' => 'in_progress'])->assertOk();
        $this->as($this->driver)->patchJson("/api/deliveries/{$failed->id}/status", ['status' => 'failed', 'failure_reason' => 'Penerima menolak'])->assertOk();
        $stockBeforeReturn = $product->fresh()->stock_quantity;
        $this->as($this->admin)->postJson("/api/deliveries/{$failed->id}/return", ['items' => [['order_item_id' => $line, 'quantity_returned' => 2, 'quantity_saleable' => 1]]])->assertCreated();
        $this->assertSame($stockBeforeReturn, $product->fresh()->stock_quantity, 'recording a return does not move stock');

        $refund = ['reason' => 'Pengiriman gagal', 'reference' => 'Tunai dikembalikan', 'idempotency_key' => 'e2e-refund', 'items' => [['order_item_id' => $line, 'quantity_restocked' => 1]]];
        $this->as($this->admin)->postJson("/api/pos/transactions/{$second->id}/refund", $refund)->assertCreated();
        $this->as($this->admin)->postJson("/api/pos/transactions/{$second->id}/refund", $refund)->assertOk();
        $this->assertSame($stockBeforeReturn + 1, $product->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::where('type', 'pos_refund')->count());
        $this->assertSame('Paid', $second->fresh()->status, 'the original order is never rewritten');
        $this->assertSame('75000.00', (string) PosRefund::sole()->amount);

        // Reconciliation: the ledger explains the stock exactly; the dashboard excludes the refunded sale.
        $ledger = StockMovement::where('product_id', $product->id)->sum('quantity_change');
        $this->assertSame($product->fresh()->stock_quantity, (int) $ledger + 10 - 0 - 0, 'ledger sum plus opening stock equals the balance');
        $metrics = $this->as($this->admin)->getJson('/api/analytics/dashboard?start_date='.now()->subDay()->toDateString().'&end_date='.now()->addDay()->toDateString())->assertOk()->json('data.metrics');
        $this->assertSame('105000.00', $metrics['payments_total']);
        foreach (['pos.checkout', 'pos.delivery_assigned', 'pos.delivery_return_recorded', 'pos.refund', 'settings.updated'] as $action) {
            $this->assertTrue(AuditLog::where('action', $action)->exists(), "missing audit event {$action}");
        }
    }

    public function test_b2b_order_to_payment_lifecycle_with_independent_reviewers(): void
    {
        // Scenario E.
        $outletUser = User::factory()->outlet()->create();
        $outlet = Outlet::factory()->create(['user_id' => $outletUser->id]);
        $product = Product::factory()->create(['price' => 100000, 'stock_quantity' => 50]);

        $orderId = $this->as($outletUser)->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 5]], 'idempotency_key' => 'e2e-b2b'])->assertCreated()->json('data.id');
        $order = Order::findOrFail($orderId);
        $this->assertNotNull($order->sales_channel_id, 'the server assigns the sales channel');
        $this->as($this->admin)->putJson("/api/orders/{$orderId}/approve")->assertOk();
        $invoice = Invoice::where('order_id', $orderId)->firstOrFail();
        $this->as($this->admin)->postJson('/api/deliveries', ['order_id' => $orderId, 'driver_id' => $this->driver->id])->assertCreated();
        $delivery = Delivery::where('order_id', $orderId)->firstOrFail();
        $this->as($this->driver)->patchJson("/api/deliveries/{$delivery->id}/status", ['status' => 'in_progress'])->assertOk();
        $this->as($this->driver)->patchJson("/api/deliveries/{$delivery->id}/status", ['status' => 'delivered', 'recipient_name' => 'Budi', 'proof_of_delivery_url' => 'https://example.com/p.jpg'])->assertOk();
        $this->assertSame('Delivered', $order->fresh()->status);

        $paymentId = $this->as($outletUser)->postJson('/api/payments', ['order_id' => $orderId, 'amount' => '200000.00', 'payment_method' => 'bank_transfer', 'idempotency_key' => 'e2e-pay-1'])->assertCreated()->json('data.id');
        $this->assertSame('pending_verification', Payment::findOrFail($paymentId)->status);
        $this->assertSame('500000.00', (string) $invoice->fresh()->balance_amount, 'a pending payment has no financial effect');

        $this->as($this->admin)->postJson("/api/payments/{$paymentId}/verify", ['verification_reference' => 'BNK-B2B-1'])->assertOk();
        $this->assertSame('300000.00', (string) $invoice->fresh()->balance_amount);

        $this->as($this->admin)->postJson("/api/payments/{$paymentId}/reverse", ['reason' => 'Salah transfer', 'idempotency_key' => 'e2e-rev'])->assertForbidden();
        $this->as($this->owner)->postJson("/api/payments/{$paymentId}/reverse", ['reason' => 'Salah transfer', 'idempotency_key' => 'e2e-rev'])->assertCreated();
        $this->assertSame('500000.00', (string) $invoice->fresh()->balance_amount, 'the outstanding balance is restored');
        $this->assertSame('Delivered', $order->fresh()->status, 'delivery history is unaffected by the reversal');
        foreach (['payment.verified', 'payment.reversed'] as $action) {
            $this->assertTrue(AuditLog::where('action', $action)->exists(), "missing audit event {$action}");
        }
    }

    public function test_security_boundaries_hold_across_the_workflows(): void
    {
        // Scenario F (the dedicated unit/feature suites cover each in depth; this asserts them in one realistic session).
        $product = Product::factory()->create(['stock_quantity' => 10, 'price' => 30000]);
        $this->postJson('/api/pos/checkout', [])->assertUnauthorized();
        $this->postJson('/api/deliveries', [])->assertUnauthorized();

        $this->as($this->admin)->patchJson('/api/admin/settings', ['pos_delivery_fee_mode' => 'free'])->assertOk();
        $this->as($this->admin)->postJson('/api/pos/checkout', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]], 'payment_method' => 'cash', 'amount_received' => '30000.00',
            'fulfillment' => 'delivery', 'delivery' => ['recipient_name' => 'Ibu Sari', 'phone' => '081234567', 'address' => 'Jl. Melati 5'], 'delivery_fee' => '0', 'idempotency_key' => 'sec-fee',
        ])->assertStatus(422);

        $this->as($this->admin)->postJson('/api/pos/checkout', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]], 'payment_method' => 'cash', 'amount_received' => '30000.00',
            'fulfillment' => 'delivery', 'delivery' => ['recipient_name' => 'Ibu Sari', 'phone' => '081234567', 'address' => 'Jl. Melati 5'], 'idempotency_key' => 'sec-ok',
        ])->assertCreated();
        $order = Order::where('source', 'pos')->latest('id')->firstOrFail();
        $sales = User::factory()->sales()->create();
        $this->as($sales)->postJson('/api/deliveries', ['order_id' => $order->id, 'driver_id' => $this->driver->id])->assertForbidden();
        $this->as($this->driver)->postJson('/api/deliveries', ['order_id' => $order->id, 'driver_id' => $this->driver->id])->assertForbidden();
        $this->as($sales)->postJson("/api/pos/transactions/{$order->id}/refund", ['reason' => 'abcde', 'reference' => 'x', 'idempotency_key' => 'sec-r'])->assertForbidden();

        $b2b = Order::create(['order_id' => 'ORD-SEC', 'outlet_id' => Outlet::factory()->create()->id, 'status' => 'Confirmed', 'total_amount' => 100, 'idempotency_key' => 'sec-b2b']);
        $this->as($this->admin)->patchJson("/api/admin/orders/{$order->id}/sales-channel", ['sales_channel_id' => $b2b->sales_channel_id ?? 1, 'reason' => 'Percobaan'])->assertStatus(409);
        $this->assertSame(0, Delivery::count());
    }
}
