<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminProductListBarcodeTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $role): static
    {
        $user = User::factory()->{$role}()->create();

        return $this->withHeader('Authorization', 'Bearer '.app(AuthService::class)->createToken($user)['token']);
    }

    public function test_admin_list_includes_barcode_strings_in_one_request_with_catalog_meta(): void
    {
        Product::factory()->create(['name' => 'Teh', 'sku' => 'T-1', 'barcode' => '0001234']);
        Product::factory()->create(['name' => 'Gula', 'sku' => 'G-1', 'barcode' => null]);

        $response = $this->as('admin')->getJson('/api/admin/products?limit=10')->assertOk();
        $rows = collect($response->json('data'))->keyBy('sku');
        $this->assertSame('0001234', $rows['T-1']['barcode']);
        $this->assertNull($rows['G-1']['barcode']);
        $this->assertSame(2, $response->json('meta.total'));
        $this->assertArrayHasKey('summary', $response->json('meta'));
        $this->assertArrayHasKey('categories', $response->json('meta'));
    }

    public function test_search_matches_name_sku_and_exact_barcode_and_filters_by_barcode_status(): void
    {
        Product::factory()->create(['name' => 'Teh Botol', 'sku' => 'TB-9', 'barcode' => '0001234']);
        Product::factory()->create(['name' => 'Gula', 'sku' => 'GL-1', 'barcode' => '12340']);
        Product::factory()->create(['name' => 'Kopi', 'sku' => 'KP-1', 'barcode' => null]);
        $skus = fn (string $query) => collect($this->as('admin')->getJson("/api/admin/products?{$query}")->assertOk()->json('data'))->pluck('sku')->sort()->values()->all();

        $this->assertSame(['TB-9'], $skus('search=0001234'), 'barcode is an exact match: 1234 inside 0001234 or 12340 must not match');
        $this->assertSame([], $skus('search=1234'));
        $this->assertSame(['TB-9'], $skus('search=botol'));
        $this->assertSame(['GL-1'], $skus('search=GL-'));
        $this->assertSame(['GL-1'], $skus('barcode=12340'));
        $this->assertSame(['GL-1', 'TB-9'], $skus('barcode_status=with'));
        $this->assertSame(['KP-1'], $skus('barcode_status=without'));
        $this->assertSame(['KP-1'], $skus('barcode_status=without&search=KP'));
    }

    public function test_pagination_sorting_and_status_filters_still_apply(): void
    {
        foreach (range(1, 5) as $i) {
            Product::factory()->create(['name' => "P{$i}", 'sku' => "S{$i}", 'is_active' => $i !== 2]);
        }
        $page = $this->as('admin')->getJson('/api/admin/products?limit=2&sort=name&order=asc&status=active')->assertOk();
        $this->assertSame(['P1', 'P3'], array_column($page->json('data'), 'name'));
        $this->assertTrue($page->json('meta.has_more'));
        $this->assertSame(4, $page->json('meta.total'));
    }

    public function test_public_catalog_contract_is_unchanged_and_never_exposes_barcode(): void
    {
        Product::factory()->create(['barcode' => '0007777']);
        foreach (['admin', 'outlet', 'sales', 'supplier'] as $role) {
            $json = $this->as($role)->getJson('/api/products?barcode=0007777&barcode_status=with')->assertOk()->getContent();
            $this->assertStringNotContainsString('0007777', $json);
            $this->assertStringNotContainsString('"barcode"', $json);
        }
    }

    public function test_admin_list_is_forbidden_for_other_roles_and_unauthenticated(): void
    {
        foreach (['outlet', 'sales', 'driver', 'supplier', 'finance'] as $role) {
            $this->as($role)->getJson('/api/admin/products')->assertForbidden();
        }
        $this->flushHeaders()->getJson('/api/admin/products')->assertUnauthorized();
    }
}
