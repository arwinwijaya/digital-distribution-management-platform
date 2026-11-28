<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\RoleMenuAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Admin product CRUD from the "Harga Produk" menu: create, edit details,
 * and "delete" (soft: is_active=false so order/price history is preserved).
 */
class AdminProductManagementTest extends TestCase
{
    use RefreshDatabase;

    private function loginAs(string $state): string
    {
        $email = "{$state}-pm@example.com";
        User::factory()->{$state}()->create([
            'email' => $email,
            'password' => Hash::make('password123'),
        ]);

        return $this->postJson('/api/auth/login', [
            'email' => $email,
            'password' => 'password123',
        ])->json('data.token');
    }

    private function auth(string $token): static
    {
        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Kopi Baru',
            'sku' => 'KOPI-001',
            'price' => 12500,
            'stock_quantity' => 30,
            'category' => 'beverage',
            'description' => 'Kopi bubuk',
            'is_active' => true,
        ], $overrides);
    }

    // ---- create -------------------------------------------------------

    public function test_admin_can_create_product(): void
    {
        $token = $this->loginAs('admin');

        $this->auth($token)->postJson('/api/admin/products', $this->payload())
            ->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.name', 'Kopi Baru')
            ->assertJsonPath('data.sku', 'KOPI-001')
            ->assertJsonPath('data.price', '12500.00')
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('products', ['sku' => 'KOPI-001', 'stock_quantity' => 30, 'category' => 'beverage']);
    }

    public function test_platform_owner_can_create_product(): void
    {
        $token = $this->loginAs('platformOwner');

        $this->auth($token)->postJson('/api/admin/products', $this->payload())->assertCreated();
    }

    public function test_create_requires_name_sku_and_price(): void
    {
        $token = $this->loginAs('admin');

        $this->auth($token)->postJson('/api/admin/products', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'sku', 'price']);
    }

    public function test_create_rejects_duplicate_sku_negative_price_and_negative_stock(): void
    {
        $token = $this->loginAs('admin');
        Product::factory()->create(['sku' => 'KOPI-001']);

        $this->auth($token)->postJson('/api/admin/products', $this->payload())
            ->assertUnprocessable()->assertJsonValidationErrors(['sku']);

        $this->auth($token)->postJson('/api/admin/products', $this->payload(['sku' => 'X-1', 'price' => -1, 'stock_quantity' => -5]))
            ->assertUnprocessable()->assertJsonValidationErrors(['price', 'stock_quantity']);
    }

    public function test_create_rejects_overlong_fields(): void
    {
        $token = $this->loginAs('admin');

        $this->auth($token)->postJson('/api/admin/products', $this->payload(['name' => str_repeat('a', 256)]))
            ->assertUnprocessable()->assertJsonValidationErrors(['name']);
    }

    public function test_non_admin_cannot_write_products(): void
    {
        $product = Product::factory()->create();

        foreach (['supplier', 'outlet', 'sales'] as $state) {
            $token = $this->loginAs($state);

            $this->auth($token)->postJson('/api/admin/products', $this->payload())->assertForbidden();
            $this->auth($token)->patchJson("/api/admin/products/{$product->id}/details", $this->payload())->assertForbidden();
            $this->auth($token)->deleteJson("/api/admin/products/{$product->id}")->assertForbidden();
        }

        $this->assertDatabaseMissing('products', ['sku' => 'KOPI-001']);
        $this->assertTrue((bool) $product->fresh()->is_active);
    }

    // ---- edit details -------------------------------------------------

    public function test_admin_can_edit_product_details(): void
    {
        $token = $this->loginAs('admin');
        $product = Product::factory()->create(['sku' => 'OLD-1', 'price' => 10000]);

        $this->auth($token)->patchJson("/api/admin/products/{$product->id}/details", $this->payload([
            'sku' => 'NEW-1', 'name' => 'Nama Baru', 'is_active' => false,
        ]))->assertOk()
            ->assertJsonPath('data.sku', 'NEW-1')
            ->assertJsonPath('data.name', 'Nama Baru')
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('products', ['id' => $product->id, 'sku' => 'NEW-1', 'is_active' => false]);
        $this->assertSame(0, ProductPriceHistory::where('product_id', $product->id)->count());
    }

    public function test_edit_allows_keeping_own_sku_but_rejects_another_products_sku(): void
    {
        $token = $this->loginAs('admin');
        $product = Product::factory()->create(['sku' => 'OWN-1']);
        Product::factory()->create(['sku' => 'TAKEN-1']);

        $this->auth($token)->patchJson("/api/admin/products/{$product->id}/details", $this->payload(['sku' => 'OWN-1']))
            ->assertOk();

        $this->auth($token)->patchJson("/api/admin/products/{$product->id}/details", $this->payload(['sku' => 'TAKEN-1']))
            ->assertUnprocessable()->assertJsonValidationErrors(['sku']);
    }

    public function test_metadata_edit_preserves_current_price_status_and_history(): void
    {
        $token = $this->loginAs('admin');
        $product = Product::factory()->create(['price' => 10000]);
        $url = "/api/admin/products/{$product->id}";

        $this->auth($token)->patchJson($url, ['price' => 15000])->assertOk();
        $this->auth($token)->deleteJson($url)->assertOk();
        $this->auth($token)->patchJson("{$url}/details", ['name' => 'Nama Baru'])
            ->assertOk()->assertJsonPath('data.name', 'Nama Baru')
            ->assertJsonPath('data.price', '15000.00')->assertJsonPath('data.is_active', false);
        $this->auth($token)->patchJson("{$url}/details", ['name' => 'Nama Lain', 'price' => 10000])
            ->assertOk()->assertJsonPath('data.price', '15000.00');
        $this->assertSame(1, ProductPriceHistory::where('product_id', $product->id)->count());
    }

    public function test_admin_with_read_only_rbac_cannot_write_products(): void
    {
        $token = $this->loginAs('admin');
        $product = Product::factory()->create();
        RoleMenuAccess::where('role', 'admin')->where('menu_key', 'admin_products')->update(['level' => 'read']);

        $this->auth($token)->postJson('/api/admin/products', $this->payload())->assertForbidden();
        $this->auth($token)->patchJson("/api/admin/products/{$product->id}/details", ['name' => 'Nama Baru'])->assertForbidden();
        $this->auth($token)->deleteJson("/api/admin/products/{$product->id}")->assertForbidden();
    }

    public function test_edit_unknown_product_returns_404(): void
    {
        $token = $this->loginAs('admin');

        $this->auth($token)->patchJson('/api/admin/products/99999/details', $this->payload())->assertNotFound();
    }

    // ---- delete (soft) ------------------------------------------------

    public function test_delete_deactivates_product_and_preserves_orders_and_price_history(): void
    {
        $token = $this->loginAs('admin');
        $product = Product::factory()->create(['price' => 10000]);
        $order = Order::create([
            'order_id' => 'ORD-PM-001',
            'outlet_id' => Outlet::factory()->create()->id,
            'status' => 'New',
            'total_amount' => 10000,
            'idempotency_key' => 'pm-001',
        ]);
        $item = OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id]);
        ProductPriceHistory::create(['product_id' => $product->id, 'old_price' => 9000, 'new_price' => 10000]);

        $this->auth($token)->deleteJson("/api/admin/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('products', ['id' => $product->id, 'is_active' => false]);
        $this->assertDatabaseHas('order_items', ['id' => $item->id, 'product_id' => $product->id]);
        $this->assertSame(1, ProductPriceHistory::where('product_id', $product->id)->count());
        $this->assertFalse($product->fresh()->isPurchasable());
    }

    public function test_delete_is_idempotent_and_unknown_product_is_404(): void
    {
        $token = $this->loginAs('admin');
        $product = Product::factory()->create(['is_active' => false]);

        $this->auth($token)->deleteJson("/api/admin/products/{$product->id}")->assertOk();
        $this->auth($token)->deleteJson('/api/admin/products/99999')->assertNotFound();
    }

    public function test_existing_price_only_patch_still_works(): void
    {
        $token = $this->loginAs('admin');
        $product = Product::factory()->create(['price' => 10000]);

        $this->auth($token)->patchJson("/api/admin/products/{$product->id}", ['price' => 15000])
            ->assertOk()->assertJsonPath('data.price', '15000.00');
    }
}
