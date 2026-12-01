<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\RoleMenuAccess;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** D6: non-cash POS payments are verified (permission + reference + exact amount) before anything is created. */
class PosNonCashCheckoutTest extends TestCase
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

    /** @return array<string, mixed> */
    private function payload(Product $product, array $overrides = []): array
    {
        return array_merge([
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'bank_transfer', 'verification_reference' => 'BNK-0001', 'amount_received' => '15000.00',
            'fulfillment' => 'handover', 'idempotency_key' => 'nc-'.uniqid(),
        ], $overrides);
    }

    private function product(): Product
    {
        return Product::factory()->create(['stock_quantity' => 10, 'price' => 7500]);
    }

    private function assertNothingCreated(Product $product, int $stock = 10): void
    {
        $this->assertSame(0, Order::where('source', 'pos')->count());
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, Invoice::count());
        $this->assertSame($stock, $product->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::where('type', 'pos_sale')->count());
    }

    public function test_verified_non_cash_checkout_creates_order_invoice_payment_and_stock_movement_atomically(): void
    {
        $product = $this->product();

        $response = $this->as()->postJson('/api/pos/checkout', $this->payload($product))->assertCreated();

        $response->assertJsonPath('data.payment_method', 'bank_transfer')
            ->assertJsonPath('data.verification_reference', 'BNK-0001')
            ->assertJsonPath('data.total', '15000.00')
            ->assertJsonPath('data.change', '0.00')
            ->assertJsonPath('data.invoice_status', 'paid');
        $payment = Payment::sole();
        $this->assertSame('bank_transfer', $payment->payment_method);
        $this->assertSame('BNK-0001', $payment->verification_reference);
        $this->assertSame('pos_attested', $payment->verification_source);
        $this->assertNotNull($payment->verified_by);
        $this->assertSame($payment->verified_by, $payment->recorded_by);
        $this->assertSame(8, $product->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::where('type', 'pos_sale')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'pos.checkout', 'result' => 'success']);
        $this->assertSame('bank_transfer', AuditLog::where('action', 'pos.checkout')->first()->summary['payment_method']);
    }

    public function test_a_pending_non_cash_record_is_never_created_when_verification_input_is_missing_or_wrong(): void
    {
        $product = $this->product();

        $this->as()->postJson('/api/pos/checkout', $this->payload($product, ['verification_reference' => null]))->assertUnprocessable()->assertJsonValidationErrors('verification_reference');
        $this->as()->postJson('/api/pos/checkout', $this->payload($product, ['verification_reference' => '   ']))->assertUnprocessable();
        $this->as()->postJson('/api/pos/checkout', $this->payload($product, ['amount_received' => '14999.99']))->assertUnprocessable()->assertJsonValidationErrors('amount_received');
        $this->as()->postJson('/api/pos/checkout', $this->payload($product, ['amount_received' => '20000.00']))->assertUnprocessable()->assertJsonValidationErrors('amount_received');

        $this->assertNothingCreated($product);
    }

    public function test_a_server_side_price_change_after_the_cart_was_built_requires_a_fresh_exact_verification(): void
    {
        $product = $this->product();
        $product->update(['price' => 8000]);   // cashier verified 15,000 against the old price; server now totals 16,000

        $this->as()->postJson('/api/pos/checkout', $this->payload($product))->assertUnprocessable()->assertJsonValidationErrors('amount_received');

        $this->assertNothingCreated($product);
    }

    public function test_only_actors_holding_kasir_verify_can_attest_non_cash_but_cash_is_unaffected(): void
    {
        $product = $this->product();
        RoleMenuAccess::where('role', 'admin')->where('menu_key', 'kasir_verify')->delete();

        $this->as('admin')->postJson('/api/pos/checkout', $this->payload($product))->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['action' => 'pos.noncash_verify_denied', 'result' => 'failure']);
        $this->assertNothingCreated($product);

        $this->as('admin')->postJson('/api/pos/checkout', $this->payload($product, ['payment_method' => 'cash', 'verification_reference' => null, 'amount_received' => '20000']))->assertCreated();
        $this->assertSame('cash', Payment::sole()->payment_method);

        foreach (['outlet', 'sales', 'driver', 'supplier', 'finance'] as $role) {
            $this->as($role)->postJson('/api/pos/checkout', $this->payload($product, ['idempotency_key' => 'x-'.$role]))->assertForbidden();
        }
    }

    public function test_a_reference_can_back_only_one_payment_and_the_database_enforces_it(): void
    {
        $product = $this->product();
        $this->as()->postJson('/api/pos/checkout', $this->payload($product))->assertCreated();

        $this->as()->postJson('/api/pos/checkout', $this->payload($product))->assertUnprocessable()->assertJsonValidationErrors('verification_reference');
        $this->assertSame(1, Payment::count());
        $this->assertSame(8, $product->fresh()->stock_quantity, 'the rejected sale must not move stock');

        // Race-proof backstop: even a direct insert cannot reuse the reference for the same method.
        $order = Order::where('source', 'pos')->first();
        $this->expectException(QueryException::class);
        Payment::create([
            'order_id' => $order->id, 'outlet_id' => $order->outlet_id, 'amount' => '1.00', 'payment_method' => 'bank_transfer',
            'status' => 'completed', 'idempotency_key' => 'dup-direct', 'verification_reference' => 'BNK-0001',
        ]);
    }

    public function test_the_same_reference_may_exist_under_a_different_method(): void
    {
        $product = $this->product();
        $this->as()->postJson('/api/pos/checkout', $this->payload($product, ['payment_method' => 'bank_transfer']))->assertCreated();
        PaymentMethod::create(['code' => 'qris', 'name' => 'QRIS', 'type' => 'other']);

        $this->as()->postJson('/api/pos/checkout', $this->payload($product, ['payment_method' => 'qris']))->assertCreated();
        $this->assertSame(2, Payment::count());
    }

    public function test_a_retried_request_replays_one_sale_and_a_changed_cart_cannot_reuse_the_key(): void
    {
        $product = $this->product();
        $body = $this->payload($product, ['idempotency_key' => 'nc-retry']);
        $user = User::factory()->admin()->create();
        $auth = ['Authorization' => 'Bearer '.app(AuthService::class)->createToken($user)['token']];

        $first = $this->withHeaders($auth)->postJson('/api/pos/checkout', $body)->assertCreated();
        $second = $this->withHeaders($auth)->postJson('/api/pos/checkout', $body)->assertOk();

        $this->assertSame($first->json('data.order_id'), $second->json('data.order_id'));
        $this->assertSame(1, Payment::count());
        $this->assertSame(1, StockMovement::where('type', 'pos_sale')->count());

        $changed = $body;
        $changed['items'][0]['quantity'] = 3;
        $changed['amount_received'] = '22500.00';
        $this->withHeaders($auth)->postJson('/api/pos/checkout', $changed)->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->assertSame(8, $product->fresh()->stock_quantity);
    }

    public function test_a_failed_checkout_after_verification_leaves_a_traceable_exception_record_and_no_financial_rows(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 1, 'price' => 7500]);

        $this->as()->postJson('/api/pos/checkout', $this->payload($product, ['verification_reference' => 'BNK-LOST', 'amount_received' => '15000.00']))
            ->assertUnprocessable();

        $this->assertNothingCreated($product, 1);
        $failure = AuditLog::where('action', 'pos.noncash_checkout_failed')->firstOrFail();
        $this->assertSame('failure', $failure->result);
        $this->assertSame('BNK-LOST', $failure->summary['verification_reference']);
        $this->assertStringContainsString('No refund was issued', $failure->summary['note']);
        $this->assertSame('bank_transfer', $failure->entity_id);
    }

    public function test_inactive_or_unknown_payment_methods_are_refused(): void
    {
        $product = $this->product();
        PaymentMethod::where('code', 'bank_transfer')->update(['is_active' => false]);

        $this->as()->postJson('/api/pos/checkout', $this->payload($product))->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->as()->postJson('/api/pos/checkout', $this->payload($product, ['payment_method' => 'bitcoin']))->assertUnprocessable();
        $this->assertNothingCreated($product);
    }

    public function test_options_expose_active_methods_and_whether_the_caller_may_verify_non_cash(): void
    {
        $response = $this->as()->getJson('/api/pos/options')->assertOk();
        $codes = array_column($response->json('data.payment_methods'), 'code');
        $this->assertContains('cash', $codes);
        $this->assertContains('bank_transfer', $codes);
        $this->assertTrue($response->json('data.can_verify_noncash'));

        RoleMenuAccess::where('role', 'admin')->where('menu_key', 'kasir_verify')->delete();
        $this->assertFalse($this->as('admin')->getJson('/api/pos/options')->json('data.can_verify_noncash'));
    }
}
