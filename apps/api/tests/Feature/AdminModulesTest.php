<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\SalesChannel;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Sales channels, stock ledger and audit log (admin-scoped modules). */
class AdminModulesTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $role = 'admin'): static
    {
        $user = User::factory()->{$role}()->create();

        return $this->withHeader('Authorization', 'Bearer '.app(AuthService::class)->createToken($user)['token']);
    }

    public function test_sales_channel_crud_validates_and_audits(): void
    {
        $this->assertDatabaseHas('sales_channels', ['code' => 'POS-PUSAT']);

        $created = $this->as()->postJson('/api/admin/sales-channels', ['code' => ' wa-1 ', 'name' => 'WhatsApp', 'type' => 'whatsapp'])
            ->assertCreated()->assertJsonPath('data.code', 'WA-1');
        $id = $created->json('data.id');

        $this->as()->postJson('/api/admin/sales-channels', ['code' => 'WA-1', 'name' => 'Dup', 'type' => 'other'])->assertUnprocessable();
        $this->as()->postJson('/api/admin/sales-channels', ['code' => 'X', 'name' => 'Bad', 'type' => 'nope'])->assertUnprocessable();

        $this->as()->patchJson("/api/admin/sales-channels/{$id}", ['name' => 'WA Toko', 'is_active' => false])
            ->assertOk()->assertJsonPath('data.is_active', false);
        $active = $this->as()->getJson('/api/admin/sales-channels?active_only=1')->json('data');
        $this->assertNotContains('WA-1', array_column($active, 'code'));

        $this->assertDatabaseHas('audit_logs', ['action' => 'sales_channel.created', 'entity_id' => (string) $id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'sales_channel.updated', 'entity_id' => (string) $id]);
    }

    public function test_referenced_channel_is_deactivated_not_deleted_and_unreferenced_is_deleted(): void
    {
        $used = SalesChannel::create(['code' => 'USED', 'name' => 'Used', 'type' => 'other']);
        $free = SalesChannel::create(['code' => 'FREE', 'name' => 'Free', 'type' => 'other']);
        $order = Order::create(['order_id' => 'ORD-T-1', 'outlet_id' => Outlet::factory()->create()->id, 'status' => 'New', 'total_amount' => 1000, 'idempotency_key' => 'ord-t-1']);
        DB::table('orders')->where('id', $order->id)->update(['sales_channel_id' => $used->id]);

        $this->as()->deleteJson("/api/admin/sales-channels/{$used->id}")->assertOk();
        $this->assertDatabaseHas('sales_channels', ['id' => $used->id, 'is_active' => false]);
        $this->as()->deleteJson("/api/admin/sales-channels/{$free->id}")->assertOk();
        $this->assertDatabaseMissing('sales_channels', ['id' => $free->id]);
    }

    public function test_non_admin_roles_cannot_use_admin_modules(): void
    {
        foreach (['outlet', 'sales', 'driver', 'supplier'] as $role) {
            $this->as($role)->postJson('/api/admin/sales-channels', ['code' => 'Z', 'name' => 'Z', 'type' => 'other'])->assertForbidden();
            $this->as($role)->getJson('/api/admin/audit-logs')->assertForbidden();
            $this->as($role)->postJson('/api/admin/stock-movements', [])->assertForbidden();
        }
    }

    public function test_stock_movements_keep_ledger_and_balance_consistent_and_are_idempotent(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 0]);
        $body = fn (string $type, int $qty, string $key) => ['product_id' => $product->id, 'type' => $type, 'quantity' => $qty, 'reason' => 'Test', 'idempotency_key' => $key];

        $this->as()->postJson('/api/admin/stock-movements', $body('stock_in', 10, 'k1'))->assertCreated()->assertJsonPath('data.balance_after', 10);
        $this->as()->postJson('/api/admin/stock-movements', $body('stock_in', 10, 'k1'))->assertOk();
        $this->assertSame(10, $product->fresh()->stock_quantity, 'retry must not double-apply');

        $this->as()->postJson('/api/admin/stock-movements', $body('stock_out', 4, 'k2'))->assertCreated()->assertJsonPath('data.balance_after', 6);
        $this->as()->postJson('/api/admin/stock-movements', $body('stock_out', 7, 'k3'))->assertUnprocessable();
        $this->as()->postJson('/api/admin/stock-movements', $body('stock_in', -1, 'k4'))->assertUnprocessable();
        $this->as()->postJson('/api/admin/stock-movements', $body('adjustment', -2, 'k5'))->assertCreated();
        $this->as()->postJson('/api/admin/stock-movements', $body('stock_in', 99, 'k1'))->assertUnprocessable();

        $this->assertSame(4, $product->fresh()->stock_quantity);
        $this->assertSame(4, (int) StockMovement::where('product_id', $product->id)->sum('quantity_change'));
        $this->as()->getJson('/api/admin/stock-movements?product_id='.$product->id)->assertOk()->assertJsonPath('meta.total', 3);
        $this->as()->getJson('/api/admin/inventory?search='.urlencode($product->sku))->assertOk()->assertJsonPath('data.0.stock_quantity', 4);
        $this->assertDatabaseHas('audit_logs', ['action' => 'stock.stock_in', 'entity_id' => (string) $product->id]);
    }

    public function test_inventory_balances_expose_the_barcode_with_leading_zeros_to_authorized_roles_only(): void
    {
        $product = Product::factory()->create(['barcode' => '000123456', 'stock_quantity' => 3]);

        // The Product model hides `barcode` from default serialization; the admin inventory ledger must expose it explicitly
        // (its UI has a Barcode column and searches by it).
        $this->as()->getJson('/api/admin/inventory?search=000123456')
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.barcode', '000123456');

        $this->as('outlet')->getJson('/api/admin/inventory?search=000123456')->assertForbidden();
    }

    public function test_product_admin_changes_are_audited_and_stock_edits_are_ledgered(): void
    {
        $created = $this->as()->postJson('/api/admin/products', ['name' => 'Teh', 'sku' => 'TEH-9', 'price' => 5000, 'stock_quantity' => 12])
            ->assertCreated();
        $id = $created->json('data.id');
        $this->assertDatabaseHas('stock_movements', ['product_id' => $id, 'type' => 'adjustment', 'quantity_change' => 12, 'balance_after' => 12]);

        $this->as()->patchJson("/api/admin/products/{$id}/details", ['stock_quantity' => 20])->assertOk();
        $this->assertDatabaseHas('stock_movements', ['product_id' => $id, 'quantity_change' => 8, 'balance_after' => 20]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.created', 'entity_id' => (string) $id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.updated', 'entity_id' => (string) $id]);

        $this->as()->patchJson("/api/admin/products/{$id}", ['price' => 6000])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.price_changed', 'entity_id' => (string) $id]);
    }

    public function test_audit_log_lists_newest_first_with_user_and_filters_and_drops_secrets(): void
    {
        $admin = User::factory()->admin()->create();
        $token = app(AuthService::class)->createToken($admin)['token'];
        $this->actingAs($admin, 'api');
        app(AuditLogService::class)->record('x.one', 'thing', 1, ['password' => 'p', 'token' => 't', 'note' => 'ok', 'nested' => ['a' => 1]]);
        app(AuditLogService::class)->record('x.two', 'thing', 2);
        $this->assertSame(['note' => 'ok'], AuditLog::where('action', 'x.one')->first()->summary);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/admin/audit-logs')->assertOk();
        $this->assertSame('x.two', $response->json('data.0.action'));
        $this->assertSame($admin->id, $response->json('data.0.user.id'));
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/admin/audit-logs?action=x.one')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_b2b_order_creation_mirrors_existing_stock_deduction_once(): void
    {
        $product = Product::factory()->create(['stock_quantity' => 10, 'price' => 1000]);
        $outletUser = User::factory()->outlet()->create();
        $outlet = Outlet::factory()->create(['user_id' => $outletUser->id]);
        $token = app(AuthService::class)->createToken($outletUser)['token'];

        $this->withHeader('Authorization', 'Bearer '.$token)->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 3]], 'idempotency_key' => 'ord-1',
        ])->assertSuccessful();

        $this->assertSame(7, $product->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::where('product_id', $product->id)->where('type', 'order_deduction')->count());
        $this->assertSame(-3, (int) StockMovement::where('product_id', $product->id)->value('quantity_change'));
        $this->assertSame(7, (int) StockMovement::where('product_id', $product->id)->value('balance_after'));
    }

    public function test_outlet_and_order_money_flow_events_are_audited(): void
    {
        $created = $this->as()->postJson('/api/admin/outlets', ['name' => 'Toko Audit', 'address' => 'Jl. A 1', 'phone' => '0812345678', 'city' => 'Bandung', 'district' => 'Coblong', 'category' => \App\Models\Outlet::VALID_CATEGORIES[0]])->assertCreated();
        $outletId = $created->json('data.id');
        $this->as()->patchJson("/api/admin/outlets/{$outletId}", ['name' => 'Toko Audit 2'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'outlet.created', 'entity_id' => (string) $outletId]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'outlet.updated', 'entity_id' => (string) $outletId]);

        $product = Product::factory()->create(['stock_quantity' => 10, 'price' => 1000]);
        $outletUser = User::factory()->outlet()->create();
        Outlet::factory()->create(['user_id' => $outletUser->id]);
        $outletAuth = ['Authorization' => 'Bearer '.app(AuthService::class)->createToken($outletUser)['token']];
        $order = $this->withHeaders($outletAuth)->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]], 'idempotency_key' => 'audit-1'])->assertCreated();
        $orderId = $order->json('data.id');

        $this->as()->putJson("/api/orders/{$orderId}/approve")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.approved', 'entity_id' => (string) $orderId]);

        Order::whereKey($orderId)->update(['status' => 'Delivered']);
        $this->as()->postJson('/api/payments', ['order_id' => $orderId, 'amount' => '1000.00', 'payment_method' => 'cash', 'idempotency_key' => 'audit-pay-1'])->assertSuccessful();
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.recorded']);
    }
}
