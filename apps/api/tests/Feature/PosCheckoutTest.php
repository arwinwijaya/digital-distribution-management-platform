<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SalesChannel;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $role = 'admin'): static
    {
        $user = User::factory()->{$role}()->create();

        return $this->withHeader('Authorization', 'Bearer '.app(AuthService::class)->createToken($user)['token']);
    }

    private function seller(): Outlet
    {
        $seller = Outlet::factory()->create();
        $seller->is_pos_seller = true;
        $seller->save();
        DB::table('pos_seller_outlets')->insert(['outlet_id' => $seller->id, 'created_at' => now(), 'updated_at' => now()]);

        return $seller;
    }

    /** @return array<string, mixed> */
    private function payload(Product $product, int $qty = 2, string $received = '20000.00', string $key = 'k-1'): array
    {
        return [
            'items' => [['product_id' => $product->id, 'quantity' => $qty]],
            'payment_method' => 'cash', 'amount_received' => $received,
            'fulfillment' => 'handover', 'idempotency_key' => $key,
        ];
    }

    public function test_checkout_is_dark_while_pos_writes_are_disabled(): void
    {
        $this->seller();
        $product = Product::factory()->create(['stock_quantity' => 5, 'price' => 1000]);

        $this->as()->postJson('/api/pos/checkout', $this->payload($product))->assertStatus(503)->assertJsonPath('code', 'pos_writes_disabled');
        $this->assertSame(5, $product->fresh()->stock_quantity);
        $this->assertSame(0, Order::where('source', 'pos')->count());
    }

    public function test_cash_checkout_creates_order_invoice_payment_stock_ledger_and_audit(): void
    {
        config(['pos.writes_enabled' => true]);
        $seller = $this->seller();
        $buyer = Outlet::factory()->create();
        $product = Product::factory()->create(['stock_quantity' => 5, 'price' => 7500.50]);
        $channel = SalesChannel::where('code', 'POS-PUSAT')->first();

        $response = $this->as()->postJson('/api/pos/checkout', $this->payload($product, 2, '20000') + ['buyer_outlet_id' => $buyer->id])
            ->assertCreated()
            ->assertJsonPath('data.total', '15001.00')
            ->assertJsonPath('data.change', '4999.00')
            ->assertJsonPath('data.sales_channel.code', 'POS-PUSAT')
            ->assertJsonPath('data.buyer.id', $buyer->id)
            ->assertJsonPath('data.invoice_status', 'paid');

        $order = Order::where('source', 'pos')->firstOrFail();
        $this->assertSame($seller->id, $order->outlet_id);
        $this->assertSame('Paid', $order->status);
        $this->assertSame($channel->id, (int) $order->sales_channel_id);
        $this->assertSame($buyer->id, (int) $order->pos_buyer_outlet_id);
        $this->assertSame('handover', $order->fulfillment_method);

        $invoice = Invoice::where('order_id', $order->id)->firstOrFail();
        $this->assertSame('paid', $invoice->status);
        $this->assertSame('pos', $invoice->source);
        $this->assertSame('0.00', (string) $invoice->balance_amount);
        $this->assertStringStartsWith('POS-', $invoice->invoice_number);

        $payment = Payment::where('order_id', $order->id)->firstOrFail();
        $this->assertSame('15001.00', (string) $payment->amount);
        $this->assertSame('cash', $payment->payment_method);

        $this->assertSame(3, $product->fresh()->stock_quantity);
        $this->assertDatabaseHas('stock_movements', ['product_id' => $product->id, 'type' => 'pos_sale', 'quantity_change' => -2, 'balance_after' => 3, 'reference_id' => $order->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'pos.checkout', 'entity_id' => (string) $order->id]);

        $this->as()->getJson("/api/pos/transactions/{$order->id}/receipt")->assertOk()->assertJsonPath('data.invoice_number', $invoice->invoice_number);
        $this->as()->getJson('/api/pos/transactions')->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertSame($response->json('data.order_id'), $order->order_id);
    }

    public function test_retry_with_same_key_returns_same_receipt_without_duplicates_and_conflicting_reuse_is_rejected(): void
    {
        config(['pos.writes_enabled' => true]);
        $this->seller();
        $product = Product::factory()->create(['stock_quantity' => 5, 'price' => 1000]);
        $user = User::factory()->admin()->create();
        $auth = ['Authorization' => 'Bearer '.app(AuthService::class)->createToken($user)['token']];

        $first = $this->withHeaders($auth)->postJson('/api/pos/checkout', $this->payload($product, 1, '1000'))->assertCreated();
        $second = $this->withHeaders($auth)->postJson('/api/pos/checkout', $this->payload($product, 1, '1000'))->assertOk();

        $this->assertSame($first->json('data.order_id'), $second->json('data.order_id'));
        $this->assertSame(1, Order::where('source', 'pos')->count());
        $this->assertSame(1, Invoice::where('source', 'pos')->count());
        $this->assertSame(1, Payment::count());
        $this->assertSame(4, $product->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::where('type', 'pos_sale')->count());

        $this->withHeaders($auth)->postJson('/api/pos/checkout', $this->payload($product, 2, '2000'))->assertUnprocessable();
        $this->assertSame(4, $product->fresh()->stock_quantity);
    }

    public function test_rejections_leave_no_partial_records(): void
    {
        config(['pos.writes_enabled' => true]);
        $this->seller();
        $product = Product::factory()->create(['stock_quantity' => 1, 'price' => 1000]);
        $inactive = Product::factory()->create(['stock_quantity' => 5, 'price' => 1000, 'is_active' => false]);

        $this->as()->postJson('/api/pos/checkout', $this->payload($product, 2, '5000', 'a'))->assertUnprocessable();   // stock
        $this->as()->postJson('/api/pos/checkout', $this->payload($product, 1, '999', 'b'))->assertUnprocessable();    // short tender
        $this->as()->postJson('/api/pos/checkout', $this->payload($inactive, 1, '5000', 'c'))->assertUnprocessable();  // not purchasable
        $bank = $this->payload($product, 1, '1000', 'd');
        $bank['payment_method'] = 'bank_transfer';
        $this->as()->postJson('/api/pos/checkout', $bank)->assertUnprocessable();                                      // non-cash (D6)
        $delivery = $this->payload($product, 1, '1000', 'e');
        $delivery['fulfillment'] = 'delivery';
        $this->as()->postJson('/api/pos/checkout', $delivery)->assertUnprocessable();                                  // unsupported v1

        $technicalBuyer = $this->payload($product, 1, '1000', 'f') + ['buyer_outlet_id' => Outlet::query()->posSeller()->value('id')];
        $this->as()->postJson('/api/pos/checkout', $technicalBuyer)->assertUnprocessable();

        $this->assertSame(0, Order::where('source', 'pos')->count());
        $this->assertSame(0, Payment::count());
        $this->assertSame(1, $product->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::where('type', 'pos_sale')->count());
    }

    public function test_client_prices_are_ignored_and_other_roles_are_denied(): void
    {
        config(['pos.writes_enabled' => true]);
        $this->seller();
        $product = Product::factory()->create(['stock_quantity' => 5, 'price' => 1000]);
        $body = $this->payload($product, 1, '1000') + ['price' => 1];
        $body['items'][0]['unit_price'] = 1;

        $this->as()->postJson('/api/pos/checkout', $body)->assertCreated()->assertJsonPath('data.total', '1000.00');
        foreach (['outlet', 'sales', 'driver', 'supplier', 'finance'] as $role) {
            $this->as($role)->postJson('/api/pos/checkout', $this->payload($product, 1, '1000', 'r-'.$role))->assertForbidden();
        }
    }

    public function test_missing_technical_seller_fails_safely(): void
    {
        config(['pos.writes_enabled' => true]);
        $product = Product::factory()->create(['stock_quantity' => 5, 'price' => 1000]);

        $this->as()->postJson('/api/pos/checkout', $this->payload($product, 1, '1000'))->assertStatus(503)->assertJsonPath('code', 'pos_seller_not_provisioned');
        $this->assertSame(5, $product->fresh()->stock_quantity);
    }

    public function test_options_reports_write_state_and_selectors(): void
    {
        $this->seller();
        $this->as()->getJson('/api/pos/options')->assertOk()
            ->assertJsonPath('data.writes_enabled', false)
            ->assertJsonPath('data.seller_provisioned', true)
            ->assertJsonPath('data.sales_channels.0.code', 'POS-PUSAT');
    }

    public function test_pos_sales_count_in_dashboard_totals_but_never_as_a_customer_outlet(): void
    {
        config(['pos.writes_enabled' => true]);
        $seller = $this->seller();
        $customer = Outlet::factory()->create();
        $product = Product::factory()->create(['stock_quantity' => 5, 'price' => 1000]);
        $this->as()->postJson('/api/pos/checkout', $this->payload($product, 2, '2000'))->assertCreated();

        $dashboard = $this->as()->getJson('/api/analytics/dashboard')->assertOk();

        $this->assertSame('2000.00', $dashboard->json('data.metrics.sales_total'));
        $this->assertSame(1, $dashboard->json('data.metrics.orders_total'));
        $this->assertSame(1, $dashboard->json('data.metrics.outlets_total'), 'only the customer outlet is counted');
        $this->assertNotContains($seller->id, array_column($dashboard->json('data.outlet_performance'), 'outlet_id'));
        $insight = $this->as()->getJson('/api/analytics/insight')->assertOk();
        $this->assertSame(1, $insight->json('data.metrics.outlets_total'), 'insight must not count the technical seller either');
        $this->assertNotNull($customer->id);
    }
}
