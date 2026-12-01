<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PosRefund;
use App\Models\Product;
use App\Models\RoleMenuAccess;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** D7/D8: full POS refund, recorded as an immutable record; the original sale is never rewritten. */
class PosRefundTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pos.writes_enabled' => true]);
        $seller = Outlet::factory()->create();
        $seller->is_pos_seller = true;
        $seller->save();
        DB::table('pos_seller_outlets')->insert(['outlet_id' => $seller->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function as(string $role = 'admin'): static
    {
        $user = User::factory()->{$role}()->create();

        return $this->withHeader('Authorization', 'Bearer '.app(AuthService::class)->createToken($user)['token']);
    }

    /** @return array{0: Order, 1: Product, 2: OrderItem} */
    private function sale(int $quantity = 3, string $method = 'cash', ?string $reference = null): array
    {
        static $n = 0;
        $n++;
        $product = Product::factory()->create(['stock_quantity' => 10, 'price' => 30000]);
        $total = number_format(30000 * $quantity, 2, '.', '');
        $this->as()->postJson('/api/pos/checkout', [
            'items' => [['product_id' => $product->id, 'quantity' => $quantity]], 'payment_method' => $method,
            'amount_received' => $total, 'fulfillment' => 'handover', 'idempotency_key' => "sale-{$n}-".uniqid(),
            'verification_reference' => $reference,
        ])->assertCreated();
        $order = Order::where('source', 'pos')->latest('id')->firstOrFail();

        return [$order, $product, OrderItem::where('order_id', $order->id)->firstOrFail()];
    }

    private function body(OrderItem $item, int $restock, array $override = []): array
    {
        return array_merge([
            'reason' => 'Salah barang', 'reference' => 'Tunai dikembalikan di kasir', 'idempotency_key' => 'refund-'.uniqid(),
            'items' => [['order_item_id' => $item->id, 'quantity_restocked' => $restock]],
        ], $override);
    }

    public function test_full_refund_restocks_only_returned_goods_and_leaves_the_original_records_untouched(): void
    {
        [$order, $product, $item] = $this->sale(3);
        $invoiceBefore = Invoice::where('order_id', $order->id)->firstOrFail()->toArray();
        $paymentBefore = Payment::where('order_id', $order->id)->firstOrFail()->toArray();
        $orderBefore = $order->fresh()->toArray();
        $this->assertSame(7, $product->fresh()->stock_quantity);

        $response = $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->body($item, 2))->assertCreated();

        $response->assertJsonPath('data.refund.amount', '90000.00')
            ->assertJsonPath('data.refund.reason', 'Salah barang')
            ->assertJsonPath('data.refund.reference', 'Tunai dikembalikan di kasir')
            ->assertJsonPath('data.refund.funds_returned_outside_system', true)
            ->assertJsonPath('data.refund.items.0.quantity_sold', 3)
            ->assertJsonPath('data.refund.items.0.quantity_restocked', 2);
        $this->assertSame(9, $product->fresh()->stock_quantity, '3 sold, only the 2 returned saleable units go back');
        $movement = StockMovement::where('type', 'pos_refund')->sole();
        $this->assertSame(2, $movement->quantity_change);
        $this->assertSame(9, $movement->balance_after);
        $this->assertSame(PosRefund::first()->id, (int) $movement->reference_id);

        // Original order, invoice and payment are exactly as they were.
        $this->assertEquals($orderBefore, $order->fresh()->toArray());
        $this->assertEquals($invoiceBefore, Invoice::where('order_id', $order->id)->firstOrFail()->toArray());
        $this->assertEquals($paymentBefore, Payment::where('order_id', $order->id)->firstOrFail()->toArray());
        $this->assertSame('90000.00', (string) PosRefund::sole()->amount);
        $this->assertSame(Payment::first()->id, (int) PosRefund::sole()->payment_id);

        $audit = AuditLog::where('action', 'pos.refund')->firstOrFail();
        $this->assertSame((string) $order->id, $audit->entity_id);
        $this->assertSame(2, $audit->summary['units_restocked']);
        $this->assertSame('Salah barang', $audit->summary['reason']);
        $this->as()->getJson('/api/pos/transactions')->assertOk()->assertJsonPath('data.0.refunded', true);
    }

    public function test_refund_without_returned_goods_changes_no_stock(): void
    {
        [$order, $product, $item] = $this->sale(2);

        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->body($item, 0))->assertCreated();
        $this->as('platformOwner')->getJson("/api/pos/transactions/{$order->id}/receipt")->assertOk()->assertJsonPath('data.refund.items.0.quantity_restocked', 0);

        $this->assertSame(8, $product->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::where('type', 'pos_refund')->count());

        [$order2, $product2] = $this->sale(2);
        $this->as()->postJson("/api/pos/transactions/{$order2->id}/refund", ['reason' => 'Pelanggan batal', 'reference' => 'REF-NO-ITEMS', 'idempotency_key' => 'no-items-1'])->assertCreated();
        $this->assertSame(8, $product2->fresh()->stock_quantity, 'omitting items is the conservative default: no stock change');
    }

    public function test_cannot_restock_more_than_was_sold_or_items_of_another_sale(): void
    {
        [$order, $product, $item] = $this->sale(3);
        [, , $foreignItem] = $this->sale(1);

        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->body($item, 4))->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->body($foreignItem, 1))->assertUnprocessable();

        $this->assertSame(0, PosRefund::count());
        $this->assertSame(7, $product->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::where('type', 'pos_refund')->count());
    }

    public function test_a_transaction_can_be_refunded_once_with_idempotent_replay(): void
    {
        [$order, $product, $item] = $this->sale(3);
        $user = User::factory()->admin()->create();
        $auth = ['Authorization' => 'Bearer '.app(AuthService::class)->createToken($user)['token']];
        $body = $this->body($item, 1, ['idempotency_key' => 'refund-once']);

        $this->withHeaders($auth)->postJson("/api/pos/transactions/{$order->id}/refund", $body)->assertCreated();
        $this->withHeaders($auth)->postJson("/api/pos/transactions/{$order->id}/refund", $body)->assertOk();                              // retry: same result
        $this->withHeaders($auth)->postJson("/api/pos/transactions/{$order->id}/refund", array_merge($body, ['idempotency_key' => 'other']))->assertStatus(409); // second refund
        $this->withHeaders($auth)->postJson("/api/pos/transactions/{$order->id}/refund", array_merge($body, ['reason' => 'Alasan lain sama sekali']))->assertUnprocessable(); // same key, other content

        $this->assertSame(1, PosRefund::count());
        $this->assertSame(1, StockMovement::where('type', 'pos_refund')->count(), 'a retry must not restock twice');
        $this->assertSame(8, $product->fresh()->stock_quantity);
        $this->assertSame(1, AuditLog::where('action', 'pos.refund')->count());
    }

    public function test_reason_and_reference_are_mandatory_even_for_cash(): void
    {
        [$order, , $item] = $this->sale(1);

        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->body($item, 1, ['reason' => null]))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->body($item, 1, ['reason' => 'abc']))->assertUnprocessable();
        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->body($item, 1, ['reference' => '  ']))->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->body($item, 1, ['idempotency_key' => null]))->assertUnprocessable();

        $this->assertSame(0, PosRefund::count());
    }

    public function test_only_holders_of_kasir_refund_edit_may_refund(): void
    {
        [$order, $product, $item] = $this->sale(1);

        foreach (['outlet', 'sales', 'driver', 'supplier', 'finance'] as $role) {
            $this->as($role)->postJson("/api/pos/transactions/{$order->id}/refund", $this->body($item, 1))->assertForbidden();
        }
        // Checkout permission alone (kasir:edit) is not enough: revoke the refund key from admin.
        RoleMenuAccess::where('role', 'admin')->where('menu_key', 'kasir_refund')->delete();
        $this->as('admin')->postJson("/api/pos/transactions/{$order->id}/refund", $this->body($item, 1))->assertForbidden();
        $this->flushHeaders()->postJson("/api/pos/transactions/{$order->id}/refund", $this->body($item, 1))->assertUnauthorized();

        $this->assertSame(0, PosRefund::count());
        $this->assertSame(9, $product->fresh()->stock_quantity);
    }

    public function test_b2b_orders_cannot_be_refunded_through_the_pos_endpoint(): void
    {
        $b2b = Order::create(['order_id' => 'ORD-B2B-1', 'outlet_id' => Outlet::factory()->create()->id, 'status' => 'Paid', 'total_amount' => 1000, 'idempotency_key' => 'b2b-ref']);

        $this->as()->postJson("/api/pos/transactions/{$b2b->id}/refund", ['reason' => 'Mencoba refund B2B', 'reference' => 'X', 'idempotency_key' => 'b2b-1'])->assertNotFound();
        $this->assertSame(0, PosRefund::count());
    }

    public function test_a_refund_does_not_release_a_non_cash_reference_and_keeps_the_payment(): void
    {
        [$order, , $item] = $this->sale(1, 'bank_transfer', 'BNK-REFUNDED');
        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->body($item, 1, ['reference' => 'Transfer balik dikonfirmasi manual']))->assertCreated()
            ->assertJsonPath('data.refund.payment_method', 'bank_transfer');

        $product = Product::factory()->create(['stock_quantity' => 5, 'price' => 30000]);
        $this->as()->postJson('/api/pos/checkout', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]], 'payment_method' => 'bank_transfer', 'verification_reference' => 'BNK-REFUNDED',
            'amount_received' => '30000.00', 'fulfillment' => 'handover', 'idempotency_key' => 'reuse-1',
        ])->assertUnprocessable()->assertJsonValidationErrors('verification_reference');
        $this->assertSame('completed', Payment::where('order_id', $order->id)->firstOrFail()->status, 'the original payment stays as recorded');
    }

    public function test_refunds_share_the_pos_write_gate(): void
    {
        [$order, , $item] = $this->sale(1);
        config(['pos.writes_enabled' => false]);

        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->body($item, 1))->assertStatus(503);
        $this->assertSame(0, PosRefund::count());
    }

    public function test_the_database_allows_only_one_refund_per_order(): void
    {
        [$order] = $this->sale(1);
        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", ['reason' => 'Pelanggan batal', 'reference' => 'R1', 'idempotency_key' => 'db-1'])->assertCreated();

        $this->expectException(QueryException::class);
        PosRefund::create(['order_id' => $order->id, 'payment_id' => Payment::first()->id, 'amount' => '1.00', 'payment_method' => 'cash', 'reason' => 'x', 'reference' => 'y', 'idempotency_key' => 'db-2', 'payload_hash' => 'h']);
    }
}
