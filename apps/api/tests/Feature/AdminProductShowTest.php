<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminProductShowTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $role): static
    {
        $user = User::factory()->{$role}()->create();

        return $this->withHeader('Authorization', 'Bearer '.app(AuthService::class)->createToken($user)['token']);
    }

    public function test_admin_show_returns_barcode_as_exact_string_while_general_payloads_still_hide_it(): void
    {
        $product = Product::factory()->create(['barcode' => '0001234', 'stock_quantity' => 3]);

        $this->as('admin')->getJson("/api/admin/products/{$product->id}")
            ->assertOk()->assertJsonPath('data.barcode', '0001234')->assertJsonPath('data.sku', $product->sku);

        $list = $this->as('admin')->getJson('/api/products')->assertOk();
        $this->assertStringNotContainsString('0001234', $list->getContent());
    }

    public function test_show_is_admin_only_and_404s_for_unknown_products(): void
    {
        $product = Product::factory()->create(['barcode' => '0009']);
        foreach (['outlet', 'sales', 'driver', 'supplier', 'finance'] as $role) {
            $this->as($role)->getJson("/api/admin/products/{$product->id}")->assertForbidden();
        }
        $this->as('admin')->getJson('/api/admin/products/999999')->assertNotFound();
    }
}
