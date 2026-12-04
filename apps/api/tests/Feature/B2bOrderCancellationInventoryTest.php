<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Delivery;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AuthService;
use App\Services\CreditLimitService;
use App\Services\StockLedgerService;
use Database\Seeders\InvoiceTemplateSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * BD-08 (approved): B2B cancellation compensates inventory from the ACTUAL ledger history, not from the order status.
 *
 * Stock is deducted when the order is created (that deduction is the reservation), so a valid cancellation writes one
 * compensating `order_cancellation` movement per un-reversed `order_deduction` row. Goods that have left the warehouse
 * (a delivery that started, was delivered, or failed after starting) are never restocked by a cancel: that needs the
 * return workflow. Original ledger rows are never touched, a compensation can exist at most once per original row, and
 * the whole cancellation is one transaction.
 */
class B2bOrderCancellationInventoryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $outletUser;

    private Outlet $outlet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(InvoiceTemplateSeeder::class);
        $this->admin = User::factory()->admin()->create();
        $this->outletUser = User::factory()->outlet()->create();
        $this->outlet = Outlet::factory()->create(['user_id' => $this->outletUser->id, 'is_active' => true]);
    }

    private function actAs(User $user, string $method, string $url, array $body = [])
    {
        Cache::flush();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.app(AuthService::class)->createToken($user)['token']])->{$method}($url, $body);
    }

    private function product(int $stock = 10, int $price = 100000): Product
    {
        return Product::factory()->create(['price' => $price, 'stock_quantity' => $stock, 'is_active' => true]);
    }

    /** @param array<int, array{0: Product, 1: int}> $lines */
    private function placeOrder(array $lines): Order
    {
        $items = array_map(fn ($line) => ['product_id' => $line[0]->id, 'quantity' => $line[1]], $lines);
        $id = $this->actAs($this->outletUser, 'postJson', '/api/orders', ['items' => $items, 'idempotency_key' => 'cancel-'.uniqid()])
            ->assertCreated()->json('data.id');

        return Order::findOrFail($id);
    }

    private function approve(Order $order): void
    {
        $this->actAs($this->admin, 'putJson', "/api/orders/{$order->id}/approve")->assertOk();
    }

    private function cancel(Order $order, array $body = [], ?User $as = null)
    {
        return $this->actAs($as ?? $this->admin, 'putJson', "/api/orders/{$order->id}/cancel", $body);
    }

    private function stock(Product $product): int
    {
        return (int) $product->fresh()->stock_quantity;
    }

    private function compensations(Order $order)
    {
        return StockMovement::query()->where('type', StockLedgerService::ORDER_CANCELLATION)->where('reference_type', 'order')->where('reference_id', $order->id);
    }

    private function delivery(Order $order, string $status, bool $started): Delivery
    {
        return Delivery::create([
            'order_id' => $order->id, 'driver_id' => User::factory()->driver()->create()->id, 'assigned_by_id' => $this->admin->id,
            'status' => $status, 'assigned_at' => now()->subHour(), 'started_at' => $started ? now()->subMinutes(30) : null,
            'delivered_at' => $status === Delivery::DELIVERED ? now() : null,
        ]);
    }

    // 1 ------------------------------------------------------------------------------------------------------------

    public function test_cancelling_an_order_that_never_affected_inventory_does_not_change_stock(): void
    {
        $product = $this->product(10);
        // A legacy / externally created order: no ledger deduction was ever written for it.
        $order = Order::create(['order_id' => 'ORD-LEGACY', 'outlet_id' => $this->outlet->id, 'status' => 'New', 'total_amount' => 200000, 'idempotency_key' => 'legacy-1']);
        $order->items()->create(['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 100000, 'subtotal' => 200000]);

        $this->cancel($order)->assertOk();

        $this->assertSame('Cancelled', $order->fresh()->status);
        $this->assertSame(10, $this->stock($product), 'opening stock is never invented');
        $this->assertSame(0, $this->compensations($order)->count());
    }

    // 2 + ledger integrity -----------------------------------------------------------------------------------------

    public function test_cancelling_a_new_order_releases_the_reserved_stock_with_a_traceable_compensating_movement(): void
    {
        $product = $this->product(10);
        $order = $this->placeOrder([[$product, 3]]);
        $this->assertSame(7, $this->stock($product));
        $original = StockMovement::query()->where('type', StockLedgerService::ORDER_DEDUCTION)->where('reference_id', $order->id)->firstOrFail();
        $originalSnapshot = $original->only(['id', 'type', 'quantity_change', 'balance_after', 'reference_type', 'reference_id', 'reason', 'user_id']);

        $this->cancel($order, ['reason' => 'Outlet membatalkan pesanan'])->assertOk();

        $this->assertSame(10, $this->stock($product));
        $comp = $this->compensations($order)->sole();
        $this->assertSame(3, $comp->quantity_change);
        $this->assertSame(10, $comp->balance_after);
        $this->assertSame($original->id, (int) $comp->reverses_movement_id, 'points at the exact original ledger row');
        $this->assertSame($this->admin->id, (int) $comp->user_id, 'acting user recorded');
        $this->assertStringContainsString('Outlet membatalkan pesanan', (string) $comp->reason);
        $this->assertSame($originalSnapshot, $original->fresh()->only(array_keys($originalSnapshot)), 'the original ledger row is preserved');
        $this->assertSame(1, StockMovement::query()->where('type', StockLedgerService::ORDER_DEDUCTION)->where('reference_id', $order->id)->count());
    }

    public function test_cancellation_reason_is_optional_bounded_and_audited(): void
    {
        $product = $this->product(10);
        $order = $this->placeOrder([[$product, 1]]);

        $this->cancel($order, ['reason' => str_repeat('x', 300)])->assertStatus(422);
        $this->assertSame('New', $order->fresh()->status);

        $this->cancel($order, ['reason' => 'Stok salah pesan'])->assertOk();
        $audit = AuditLog::query()->where('action', 'order.cancelled')->where('entity_id', (string) $order->id)->latest('id')->firstOrFail();
        $this->assertSame($this->admin->id, $audit->user_id);
        $this->assertSame('Stok salah pesan', $audit->summary['reason']);
        $this->assertSame(1, $audit->summary['restored_units']);
    }

    // 3 + invoice / credit -----------------------------------------------------------------------------------------

    public function test_cancelling_a_confirmed_order_restores_each_line_and_keeps_invoice_credit_and_receivables_consistent(): void
    {
        $a = $this->product(10);
        $b = $this->product(5);
        $order = $this->placeOrder([[$a, 4], [$b, 2]]);
        $this->approve($order);
        $before = app(CreditLimitService::class)->summary($this->outlet);
        $this->assertSame('600000.00', $before['outstanding_balance']);

        $this->cancel($order)->assertOk();

        $this->assertSame(10, $this->stock($a));
        $this->assertSame(5, $this->stock($b));
        $this->assertSame(2, $this->compensations($order)->count());
        $invoice = Invoice::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(Invoice::CANCELLED, $invoice->status);
        $this->assertSame('0.00', (string) $invoice->balance_amount);
        $this->assertSame('0.00', app(CreditLimitService::class)->summary($this->outlet)['outstanding_balance']);
        $this->assertSame('Cancelled', $order->fresh()->status);
        $this->assertSame(0, Payment::where('order_id', $order->id)->count());
    }

    // 4 ------------------------------------------------------------------------------------------------------------

    public function test_a_repeated_cancellation_is_refused_and_never_restores_stock_twice(): void
    {
        $product = $this->product(10);
        $order = $this->placeOrder([[$product, 3]]);

        $this->cancel($order)->assertOk();
        $this->cancel($order)->assertStatus(409);

        $this->assertSame(10, $this->stock($product));
        $this->assertSame(1, $this->compensations($order)->count());
    }

    public function test_the_database_refuses_a_second_compensation_of_the_same_ledger_row(): void
    {
        $product = $this->product(10);
        $order = $this->placeOrder([[$product, 3]]);
        $this->cancel($order)->assertOk();
        $original = StockMovement::query()->where('type', StockLedgerService::ORDER_DEDUCTION)->where('reference_id', $order->id)->firstOrFail();

        $this->expectException(QueryException::class);
        StockMovement::create([
            'product_id' => $product->id, 'type' => StockLedgerService::ORDER_CANCELLATION, 'quantity_change' => 3, 'balance_after' => 13,
            'reference_type' => 'order', 'reference_id' => $order->id, 'reverses_movement_id' => $original->id,
        ]);
    }

    // 7 + 8 + delivery ---------------------------------------------------------------------------------------------

    public function test_goods_that_left_the_warehouse_are_never_restocked_by_a_cancellation(): void
    {
        foreach ([[Delivery::IN_PROGRESS, true], [Delivery::DELIVERED, true], [Delivery::FAILED, true]] as $i => [$status, $started]) {
            $product = $this->product(10);
            $order = $this->placeOrder([[$product, 2]]);
            $this->approve($order);
            $this->delivery($order, $status, $started);
            if ($status === Delivery::DELIVERED) {
                $order->recordStatus('Delivered', 'Delivery completed');
            }

            $this->cancel($order)->assertStatus(409);

            $this->assertSame(8, $this->stock($product), "$status: stock untouched");
            $this->assertNotSame('Cancelled', $order->fresh()->status, "$status: order unchanged");
            $this->assertSame(Invoice::UNPAID, Invoice::where('order_id', $order->id)->value('status'), "$status: invoice unchanged");
            $this->assertSame(0, $this->compensations($order)->count());
        }
    }

    public function test_a_delivery_that_has_not_started_is_closed_and_the_stock_is_released(): void
    {
        $product = $this->product(10);
        $order = $this->placeOrder([[$product, 2]]);
        $this->approve($order);
        $delivery = $this->delivery($order, Delivery::ASSIGNED, false);

        $this->cancel($order, ['reason' => 'Dibatalkan sebelum dikirim'])->assertOk();

        $this->assertSame(10, $this->stock($product));
        $this->assertSame(Delivery::FAILED, $delivery->fresh()->status);
        $this->assertStringContainsString('dibatalkan', strtolower((string) $delivery->fresh()->failure_reason));
        $this->assertTrue($delivery->statusHistory()->where('status', Delivery::FAILED)->where('actor_id', $this->admin->id)->exists());
    }

    public function test_orders_with_payment_rows_or_paid_orders_cannot_be_cancelled_and_do_not_restore_stock(): void
    {
        $product = $this->product(10);
        $order = $this->placeOrder([[$product, 2]]);
        $this->approve($order);
        Payment::create(['order_id' => $order->id, 'outlet_id' => $order->outlet_id, 'amount' => 1, 'payment_method' => 'cash', 'status' => 'pending', 'idempotency_key' => 'bd08-pay']);

        $this->cancel($order)->assertStatus(409);
        $this->assertSame(8, $this->stock($product));

        $paid = $this->placeOrder([[$product, 1]]);
        $this->approve($paid);
        $paid->forceFill(['status' => 'Paid'])->save();
        $this->cancel($paid)->assertStatus(409);
        $this->assertSame(7, $this->stock($product));
        $this->assertSame(0, $this->compensations($paid)->count());
    }

    // 12 rollback --------------------------------------------------------------------------------------------------

    public function test_a_failing_compensation_rolls_the_whole_cancellation_back(): void
    {
        $product = $this->product(10);
        $order = $this->placeOrder([[$product, 3]]);
        $this->approve($order);

        StockMovement::creating(function (StockMovement $movement): void {
            if ($movement->type === StockLedgerService::ORDER_CANCELLATION) {
                throw new \RuntimeException('ledger unavailable');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->cancel($order);
            $this->fail('the cancellation must fail when the compensation fails');
        } catch (\RuntimeException $e) {
            $this->assertSame('ledger unavailable', $e->getMessage());
        }

        $this->assertSame(7, $this->stock($product), 'stock not restored');
        $this->assertSame('Confirmed', $order->fresh()->status, 'order not cancelled');
        $this->assertSame(Invoice::UNPAID, Invoice::where('order_id', $order->id)->value('status'), 'invoice not cancelled');
        $this->assertSame(0, $this->compensations($order)->count());
    }

    // 13 authorization ---------------------------------------------------------------------------------------------

    public function test_unauthorized_actors_cannot_cancel_or_move_stock(): void
    {
        $product = $this->product(10);
        $order = $this->placeOrder([[$product, 3]]);

        foreach ([$this->outletUser, User::factory()->sales()->create(), User::factory()->finance()->create(), User::factory()->driver()->create()] as $user) {
            $this->cancel($order, [], $user)->assertForbidden();
        }
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->putJson("/api/orders/{$order->id}/cancel")->assertUnauthorized();

        $this->assertSame(7, $this->stock($product));
        $this->assertSame('New', $order->fresh()->status);
        $this->assertSame(0, $this->compensations($order)->count());
    }

    public function test_the_platform_owner_with_the_matrix_permission_cancels_with_the_same_compensation(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $product = $this->product(10);
        $order = $this->placeOrder([[$product, 3]]);

        $this->cancel($order, [], $owner)->assertOk();

        $this->assertSame(10, $this->stock($product));
        $this->assertSame($owner->id, (int) $this->compensations($order)->sole()->user_id);
    }

    // 14 reporting / reconciliation --------------------------------------------------------------------------------

    public function test_ledger_and_balance_reconcile_after_a_mix_of_orders_and_cancellations_and_the_history_is_listed(): void
    {
        $product = $this->product(20);
        $kept = $this->placeOrder([[$product, 5]]);
        $cancelled = $this->placeOrder([[$product, 4]]);
        $this->approve($cancelled);
        $this->cancel($cancelled)->assertOk();

        $movements = StockMovement::query()->where('product_id', $product->id)->orderBy('id')->get();
        $this->assertSame(20 + (int) $movements->sum('quantity_change'), $this->stock($product));
        $this->assertSame($this->stock($product), (int) $movements->last()->balance_after);
        $this->assertSame(15, $this->stock($product), 'only the kept order stays deducted');

        $listed = collect($this->actAs($this->admin, 'getJson', '/api/admin/stock-movements?limit=50')->assertOk()->json('data'))->pluck('type');
        $this->assertContains(StockLedgerService::ORDER_CANCELLATION, $listed->all());
        $this->assertSame('New', $kept->fresh()->status);
    }
}
