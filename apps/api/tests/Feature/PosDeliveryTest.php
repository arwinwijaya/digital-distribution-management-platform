<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PosDeliveryDetail;
use App\Models\PosRefund;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** POS-2: pickup/delivery fulfilment on POS checkout, delivery via the shared module, failed delivery and refund. */
class PosDeliveryTest extends TestCase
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

    private function as(string $role = 'admin', ?User $user = null): static
    {
        $user ??= User::factory()->{$role}()->create();

        return $this->withHeader('Authorization', 'Bearer '.app(AuthService::class)->createToken($user)['token']);
    }

    private function fee(string $mode, ?string $amount = null): void
    {
        $body = ['pos_delivery_fee_mode' => $mode] + ($amount !== null ? ['pos_delivery_fee_amount' => $amount] : []);
        $this->as()->patchJson('/api/admin/settings', $body)->assertOk();
    }

    private function delivery(array $override = []): array
    {
        return array_merge(['recipient_name' => 'Ibu Sari', 'phone' => '081234567', 'address' => 'Jl. Melati 5, Bandung', 'notes' => 'Pagar hijau'], $override);
    }

    private function checkout(array $override = [], ?string $key = null): TestResponse
    {
        static $n = 0;
        $n++;
        $product = $override['product'] ?? Product::factory()->create(['stock_quantity' => 10, 'price' => 30000]);
        unset($override['product']);

        return $this->as()->postJson('/api/pos/checkout', array_merge([
            'items' => [['product_id' => $product->id, 'quantity' => 3]], 'payment_method' => 'cash', 'amount_received' => '90000.00',
            'fulfillment' => 'delivery', 'delivery' => $this->delivery(), 'idempotency_key' => $key ?? "dl-{$n}-".uniqid(),
        ], $override));
    }

    /** @return array{0: Order, 1: Product, 2: OrderItem} */
    private function deliverySale(string $fee = '15000.00'): array
    {
        $this->fee('fixed', $fee);
        $product = Product::factory()->create(['stock_quantity' => 10, 'price' => 30000]);
        $total = number_format(90000 + (float) $fee, 2, '.', '');
        $this->checkout(['product' => $product, 'amount_received' => $total])->assertCreated();
        $order = Order::where('source', 'pos')->latest('id')->firstOrFail();

        return [$order, $product, OrderItem::where('order_id', $order->id)->firstOrFail()];
    }

    private function assign(Order $order, ?User $driver = null, string $as = 'admin'): TestResponse
    {
        $driver ??= User::factory()->driver()->create();

        return $this->as($as)->postJson('/api/deliveries', ['order_id' => $order->id, 'driver_id' => $driver->id]);
    }

    private function setStatus(Delivery|int $delivery, string $status, array $extra = [], ?User $as = null): TestResponse
    {
        $id = $delivery instanceof Delivery ? $delivery->id : $delivery;

        return $this->as('admin', $as)->patchJson("/api/deliveries/{$id}/status", ['status' => $status] + $extra);
    }

    private function complete(Delivery $delivery): void
    {
        $this->setStatus($delivery, 'in_progress')->assertOk();
        $this->setStatus($delivery, 'delivered', ['recipient_name' => 'Ibu Sari', 'proof_of_delivery_url' => 'https://example.com/p.jpg'])->assertOk();
    }

    public function test_pickup_and_handover_keep_the_existing_behaviour_without_any_fee_or_delivery_record(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 10, 'price' => 30000]);
        $response = $this->checkout(['product' => $product, 'fulfillment' => 'pickup', 'delivery' => null])->assertCreated();

        $response->assertJsonPath('data.total', '90000.00')->assertJsonPath('data.delivery_fee', '0.00')->assertJsonPath('data.delivery', null)
            ->assertJsonPath('data.subtotal', '90000.00');
        $this->assertSame(0, PosDeliveryDetail::count());
    }

    public function test_pickup_ignores_a_configured_fee(): void
    {
        $this->fee('fixed', '15000.00');
        $product = Product::factory()->create(['stock_quantity' => 10, 'price' => 30000]);

        $this->checkout(['product' => $product, 'fulfillment' => 'pickup', 'delivery' => null])->assertCreated()->assertJsonPath('data.total', '90000.00');
    }

    public function test_delivery_is_refused_until_the_fee_is_configured_and_nothing_is_created(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 10, 'price' => 30000]);

        $this->checkout(['product' => $product])->assertStatus(422)->assertJsonValidationErrors('fulfillment');
        $this->assertSame(0, Order::where('source', 'pos')->count());
        $this->assertSame(10, $product->fresh()->stock_quantity);
        $this->assertSame('unconfigured', $this->as()->getJson('/api/pos/options')->json('data.delivery.mode'));
    }

    public function test_free_delivery_costs_nothing_and_is_explicitly_configured(): void
    {
        $this->fee('free');
        $response = $this->checkout()->assertCreated();

        $response->assertJsonPath('data.delivery_fee', '0.00')->assertJsonPath('data.total', '90000.00')
            ->assertJsonPath('data.delivery.fee_mode', 'free')->assertJsonPath('data.delivery.status', 'awaiting_driver')
            ->assertJsonPath('data.invoice_status', 'paid');
    }

    public function test_a_fixed_fee_is_added_server_side_and_a_client_fee_is_rejected(): void
    {
        $this->fee('fixed', '15000.00');

        $this->checkout(['delivery_fee' => '0'])->assertStatus(422);
        $this->checkout(['amount_received' => '90000.00'])->assertStatus(422)->assertJsonValidationErrors('amount_received');
        $response = $this->checkout(['amount_received' => '110000.00'])->assertCreated();

        $response->assertJsonPath('data.subtotal', '90000.00')->assertJsonPath('data.delivery_fee', '15000.00')
            ->assertJsonPath('data.total', '105000.00')->assertJsonPath('data.change', '5000.00');
        $order = Order::where('source', 'pos')->firstOrFail();
        $this->assertSame('105000.00', (string) $order->total_amount);
        $this->assertSame('105000.00', (string) Payment::where('order_id', $order->id)->sole()->amount);
        $this->assertSame('Paid', $order->status);
    }

    public function test_the_fee_is_frozen_on_the_order_when_the_setting_changes_later(): void
    {
        [$order] = $this->deliverySale('15000.00');
        $this->fee('fixed', '40000.00');

        $receipt = $this->as()->getJson("/api/pos/transactions/{$order->id}/receipt")->assertOk();
        $receipt->assertJsonPath('data.delivery_fee', '15000.00')->assertJsonPath('data.total', '105000.00');
        $this->assertSame('15000.00', (string) PosDeliveryDetail::where('order_id', $order->id)->sole()->delivery_fee);
    }

    public function test_the_fee_setting_validates_and_is_audited(): void
    {
        $this->as()->patchJson('/api/admin/settings', ['pos_delivery_fee_mode' => 'fixed'])->assertStatus(422);
        $this->as()->patchJson('/api/admin/settings', ['pos_delivery_fee_mode' => 'fixed', 'pos_delivery_fee_amount' => '-1'])->assertStatus(422);
        $this->as()->patchJson('/api/admin/settings', ['pos_delivery_fee_mode' => 'distance'])->assertStatus(422);
        $this->fee('fixed', '12000.50');

        $this->assertSame('fixed', AuditLog::where('action', 'settings.updated')->latest('id')->firstOrFail()->summary['pos_delivery_fee_mode']);
        $this->assertSame('12000.50', $this->as()->getJson('/api/pos/options')->json('data.delivery.fee'));
    }

    public function test_delivery_needs_recipient_details(): void
    {
        $this->fee('free');
        $this->checkout(['delivery' => null])->assertStatus(422)->assertJsonValidationErrors('delivery');
        $this->checkout(['delivery' => $this->delivery(['address' => ''])])->assertStatus(422);
        $this->checkout(['delivery' => $this->delivery(['phone' => ''])])->assertStatus(422);
    }

    public function test_non_cash_delivery_must_verify_the_complete_payable_total(): void
    {
        $this->fee('fixed', '15000.00');
        $product = Product::factory()->create(['stock_quantity' => 10, 'price' => 30000]);
        $non = ['product' => $product, 'payment_method' => 'bank_transfer', 'verification_reference' => 'BNK-DLV-1'];

        $this->checkout($non + ['amount_received' => '90000.00'])->assertStatus(422)->assertJsonValidationErrors('amount_received');
        $this->assertSame(0, Payment::count());
        $this->checkout($non + ['amount_received' => '105000.00'])->assertCreated()->assertJsonPath('data.total', '105000.00');
        $this->assertSame('completed', Payment::sole()->status);
        $this->assertSame('105000.00', (string) Payment::sole()->amount);
    }

    public function test_assigning_and_completing_a_delivery_keeps_the_order_paid_and_stock_untouched(): void
    {
        [$order, $product] = $this->deliverySale();
        $stockAfterSale = $product->fresh()->stock_quantity;
        $movements = StockMovement::count();
        $paymentBefore = Payment::where('order_id', $order->id)->firstOrFail()->toArray();

        $response = $this->assign($order)->assertCreated();
        $delivery = Delivery::findOrFail($response->json('data.id'));
        $response->assertJsonPath('data.order.source', 'pos')->assertJsonPath('data.order.pos_delivery.recipient_name', 'Ibu Sari');
        $this->complete($delivery);

        $this->assertSame('Paid', $order->fresh()->status, 'fulfilment never rewrites the financial state');
        $this->assertSame('delivered', $delivery->fresh()->status);
        $this->assertEquals($paymentBefore, Payment::where('order_id', $order->id)->firstOrFail()->toArray());
        $this->assertSame($stockAfterSale, $product->fresh()->stock_quantity, 'stock is deducted once, at checkout');
        $this->assertSame($movements, StockMovement::count());
        $this->assertSame('delivered', $this->as()->getJson("/api/pos/transactions/{$order->id}/receipt")->json('data.delivery.status'));
        // Completing twice is refused.
        $this->setStatus($delivery, 'delivered', ['recipient_name' => 'x', 'proof_of_delivery_url' => 'https://example.com/p.jpg'])->assertStatus(422);
        $this->assertSame($stockAfterSale, $product->fresh()->stock_quantity);
        $this->assertSame(1, AuditLog::where('action', 'pos.delivery_assigned')->count());
    }

    public function test_only_administrators_assign_pos_deliveries_and_pickup_orders_are_not_dispatchable(): void
    {
        [$order] = $this->deliverySale();
        $driver = User::factory()->driver()->create();
        $this->assign($order, $driver, 'sales')->assertForbidden();
        $this->assign($order, $driver, 'driver')->assertForbidden();
        $this->assertSame(0, Delivery::count());

        $product = Product::factory()->create(['stock_quantity' => 10, 'price' => 30000]);
        $this->checkout(['product' => $product, 'fulfillment' => 'pickup', 'delivery' => null, 'amount_received' => '90000.00'])->assertCreated();
        $pickup = Order::where('source', 'pos')->latest('id')->firstOrFail();
        $this->assign($pickup, $driver)->assertStatus(409)->assertJsonPath('code', 'b2b_order_required');
        $this->assertSame(0, Delivery::count());
    }

    public function test_a_second_assignment_is_refused_and_reassignment_follows_the_rules(): void
    {
        [$order] = $this->deliverySale();
        $first = User::factory()->driver()->create();
        $second = User::factory()->driver()->create();
        $delivery = Delivery::findOrFail($this->assign($order, $first)->assertCreated()->json('data.id'));
        $this->assign($order, $second)->assertStatus(409);

        $this->as('sales')->patchJson("/api/deliveries/{$delivery->id}/driver", ['driver_id' => $second->id, 'reason' => 'Driver sakit'])->assertForbidden();
        $this->as()->patchJson("/api/deliveries/{$delivery->id}/driver", ['driver_id' => $second->id, 'reason' => 'abc'])->assertStatus(422);
        $this->as()->patchJson("/api/deliveries/{$delivery->id}/driver", ['driver_id' => $first->id, 'reason' => 'Driver sakit'])->assertStatus(422);
        $this->as()->patchJson("/api/deliveries/{$delivery->id}/driver", ['driver_id' => $second->id, 'reason' => 'Driver sakit'])->assertOk()
            ->assertJsonPath('data.driver_id', $second->id);

        $history = $delivery->fresh()->statusHistory->last();
        $this->assertSame($first->id, $history->metadata['previous_driver_id']);
        $this->assertSame('Driver sakit', $history->notes);
        $this->assertSame(1, AuditLog::where('action', 'delivery.driver_reassigned')->count());

        $this->setStatus($delivery, 'in_progress', [], $second)->assertOk();
        $this->as()->patchJson("/api/deliveries/{$delivery->id}/driver", ['driver_id' => $first->id, 'reason' => 'Terlambat'])->assertStatus(422);
    }

    public function test_a_driver_only_sees_and_changes_their_own_pos_delivery(): void
    {
        [$order] = $this->deliverySale();
        $owner = User::factory()->driver()->create();
        $other = User::factory()->driver()->create();
        $delivery = Delivery::findOrFail($this->assign($order, $owner)->json('data.id'));

        $this->setStatus($delivery, 'in_progress', [], $other)->assertForbidden();
        $this->as('driver', $other)->getJson("/api/deliveries/{$delivery->id}")->assertForbidden();
        $this->setStatus($delivery, 'in_progress', [], $owner)->assertOk();
    }

    public function test_a_failed_delivery_needs_a_reason_and_never_restocks_or_refunds_by_itself(): void
    {
        [$order, $product] = $this->deliverySale();
        $stock = $product->fresh()->stock_quantity;
        $delivery = Delivery::findOrFail($this->assign($order)->json('data.id'));
        $this->setStatus($delivery, 'in_progress')->assertOk();

        $this->setStatus($delivery, 'failed')->assertStatus(422);
        $this->setStatus($delivery, 'failed', ['failure_reason' => 'Alamat tidak ditemukan'])->assertOk();

        $this->assertSame('Paid', $order->fresh()->status);
        $this->assertSame($stock, $product->fresh()->stock_quantity);
        $this->assertSame(0, PosRefund::count());
        $this->assertSame('completed', Payment::where('order_id', $order->id)->sole()->status);
    }

    private function failedDelivery(): array
    {
        [$order, $product, $item] = $this->deliverySale();
        $delivery = Delivery::findOrFail($this->assign($order)->json('data.id'));
        $this->setStatus($delivery, 'in_progress')->assertOk();
        $this->setStatus($delivery, 'failed', ['failure_reason' => 'Penerima menolak'])->assertOk();

        return [$order, $product, $item, $delivery];
    }

    private function returnBody(OrderItem $item, int $returned, int $saleable): array
    {
        return ['notes' => 'Diperiksa di gudang', 'items' => [['order_item_id' => $item->id, 'quantity_returned' => $returned, 'quantity_saleable' => $saleable]]];
    }

    private function refundBody(OrderItem $item, int $restock): array
    {
        return [
            'reason' => 'Pengiriman gagal', 'reference' => 'Tunai dikembalikan', 'idempotency_key' => 'rf-'.uniqid(),
            'items' => [['order_item_id' => $item->id, 'quantity_restocked' => $restock]],
        ];
    }

    public function test_returned_goods_are_validated_and_recorded_without_moving_stock(): void
    {
        [$order, $product, $item, $delivery] = $this->failedDelivery();
        $stock = $product->fresh()->stock_quantity;

        $this->as('sales')->postJson("/api/deliveries/{$delivery->id}/return", $this->returnBody($item, 3, 3))->assertForbidden();
        $this->as()->postJson("/api/deliveries/{$delivery->id}/return", $this->returnBody($item, 4, 1))->assertStatus(422);
        $this->as()->postJson("/api/deliveries/{$delivery->id}/return", $this->returnBody($item, 2, 3))->assertStatus(422);
        $response = $this->as()->postJson("/api/deliveries/{$delivery->id}/return", $this->returnBody($item, 3, 2))->assertCreated();

        $response->assertJsonPath('data.return.items.0.quantity_saleable', 2)->assertJsonPath('data.return.items.0.quantity_returned', 3);
        $this->assertSame($stock, $product->fresh()->stock_quantity, 'recording a return never moves stock');
        $this->as()->postJson("/api/deliveries/{$delivery->id}/return", $this->returnBody($item, 3, 2))->assertStatus(409);
        $this->assertSame(1, AuditLog::where('action', 'pos.delivery_return_recorded')->count());
    }

    public function test_a_return_is_only_recorded_for_a_failed_delivery(): void
    {
        [$order, , $item] = $this->deliverySale();
        $delivery = Delivery::findOrFail($this->assign($order)->json('data.id'));

        $this->as()->postJson("/api/deliveries/{$delivery->id}/return", $this->returnBody($item, 1, 1))->assertStatus(409);
    }

    public function test_refund_after_a_failed_delivery_without_confirmed_return_restocks_nothing(): void
    {
        [$order, $product, $item] = $this->failedDelivery();
        $stock = $product->fresh()->stock_quantity;

        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->refundBody($item, 1))->assertStatus(422);
        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->refundBody($item, 0))->assertCreated();

        $this->assertSame($stock, $product->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::where('type', 'pos_refund')->count());
        $this->assertSame('Paid', $order->fresh()->status);
    }

    public function test_refund_after_a_failed_delivery_restocks_only_the_confirmed_saleable_units_once(): void
    {
        [$order, $product, $item, $delivery] = $this->failedDelivery();
        $stock = $product->fresh()->stock_quantity;
        $this->as()->postJson("/api/deliveries/{$delivery->id}/return", $this->returnBody($item, 3, 2))->assertCreated();

        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->refundBody($item, 3))->assertStatus(422);
        $body = $this->refundBody($item, 2);
        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $body)->assertCreated();
        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $body)->assertOk();

        $this->assertSame($stock + 2, $product->fresh()->stock_quantity, 'the damaged unit never re-enters stock, and replay does not restock again');
        $this->assertSame(1, StockMovement::where('type', 'pos_refund')->count());
        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->refundBody($item, 2))->assertStatus(409);
        $this->assertSame('105000.00', (string) PosRefund::sole()->amount, 'full refund includes the delivery fee');
    }

    public function test_a_delivery_that_is_out_blocks_the_refund_and_a_refunded_order_cannot_be_dispatched_or_started(): void
    {
        [$order, , $item] = $this->deliverySale();
        $delivery = Delivery::findOrFail($this->assign($order)->json('data.id'));
        $this->setStatus($delivery, 'in_progress')->assertOk();
        $this->as()->postJson("/api/pos/transactions/{$order->id}/refund", $this->refundBody($item, 0))->assertStatus(409);
        $this->assertSame(0, PosRefund::count());

        [$second, , $secondItem] = $this->deliverySale();
        $this->as()->postJson("/api/pos/transactions/{$second->id}/refund", $this->refundBody($secondItem, 3))->assertCreated();
        $this->assign($second)->assertStatus(409);

        [$third, , $thirdItem] = $this->deliverySale();
        $assigned = Delivery::findOrFail($this->assign($third)->json('data.id'));
        $this->as()->postJson("/api/pos/transactions/{$third->id}/refund", $this->refundBody($thirdItem, 3))->assertCreated();
        $this->setStatus($assigned, 'in_progress')->assertStatus(409);
        $this->setStatus($assigned, 'failed', ['failure_reason' => 'Dibatalkan karena refund'])->assertOk();
    }

    public function test_b2b_deliveries_are_unchanged(): void
    {
        $outlet = Outlet::factory()->create();
        $order = Order::create(['order_id' => 'ORD-B2B-D', 'outlet_id' => $outlet->id, 'status' => 'Confirmed', 'total_amount' => 100, 'idempotency_key' => 'b2b-d']);
        $driver = User::factory()->driver()->create();

        $delivery = Delivery::findOrFail($this->assign($order, $driver)->assertCreated()->json('data.id'));
        $this->complete($delivery);

        $this->assertSame('Delivered', $order->fresh()->status);
        $this->as('sales')->patchJson("/api/deliveries/{$delivery->id}/driver", ['driver_id' => $driver->id, 'reason' => 'whatever x'])->assertForbidden();
        $this->as()->patchJson("/api/deliveries/{$delivery->id}/driver", ['driver_id' => $driver->id, 'reason' => 'whatever x'])->assertStatus(409);
    }

    public function test_the_history_exposes_the_delivery_status(): void
    {
        [$order] = $this->deliverySale();
        $row = collect($this->as()->getJson('/api/pos/transactions')->json('data'))->firstWhere('id', $order->id);
        $this->assertSame('awaiting_driver', $row['delivery_status']);
        $this->assign($order)->assertCreated();
        $row = collect($this->as()->getJson('/api/pos/transactions')->json('data'))->firstWhere('id', $order->id);
        $this->assertSame('assigned', $row['delivery_status']);
    }

    public function test_the_dispatcher_queue_lists_only_unassigned_unrefunded_delivery_orders_for_admins(): void
    {
        [$waiting] = $this->deliverySale();
        [$assigned] = $this->deliverySale();
        [$refunded, , $item] = $this->deliverySale();
        $this->assign($assigned)->assertCreated();
        $this->as()->postJson("/api/pos/transactions/{$refunded->id}/refund", $this->refundBody($item, 0))->assertCreated();
        $driver = User::factory()->driver()->create();

        $queue = $this->as()->getJson('/api/deliveries/pos-pending')->assertOk();

        $this->assertSame([$waiting->id], collect($queue->json('data.orders'))->pluck('id')->all());
        $this->assertContains($driver->id, collect($queue->json('data.drivers'))->pluck('id')->all());
        $this->as('sales')->getJson('/api/deliveries/pos-pending')->assertForbidden();
    }
}
