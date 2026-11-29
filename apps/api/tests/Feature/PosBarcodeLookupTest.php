<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosBarcodeLookupTest extends TestCase
{
    use RefreshDatabase;

    private function token(string $role = 'admin'): string
    {
        $user = User::factory()->{$role}()->create();

        return app(AuthService::class)->createToken($user)['token'];
    }

    private function auth(string $token): static
    {
        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_pos_spec_04_rejects_unpurchasable_product_from_barcode_lookup(): void
    {
        Product::factory()->create(['name' => 'Unavailable tea', 'barcode' => '01234', 'is_active' => false]);

        $this->auth($this->token())->getJson('/api/pos/lookup?code=01234')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Produk tidak tersedia')
            ->assertJsonMissingPath('data.product');
    }

    public function test_pos_spec_65_admin_stores_barcode_exactly_preserving_leading_zeros(): void
    {
        $token = $this->token();
        $payload = ['name' => 'Teh Botol', 'sku' => 'TEH-1', 'price' => 5000, 'barcode' => '  0001234  '];

        $created = $this->auth($token)->postJson('/api/admin/products', $payload)
            ->assertCreated()
            ->assertJsonPath('data.barcode', '0001234');
        $this->assertSame('0001234', $created->json('data.barcode'));
        $this->assertSame('0001234', DB::table('products')->where('sku', 'TEH-1')->value('barcode'));

        $other = Product::factory()->create(['barcode' => null]);
        $updated = $this->auth($token)->patchJson("/api/admin/products/{$other->id}/details", ['barcode' => "\t0009876 "])
            ->assertOk();
        $this->assertSame('0009876', $updated->json('data.barcode'));
        $this->assertSame('0009876', DB::table('products')->where('id', $other->id)->value('barcode'));

        // Empty string clears to NULL (and never triggers lookup later).
        $cleared = $this->auth($token)->patchJson("/api/admin/products/{$other->id}/details", ['barcode' => '   '])
            ->assertOk();
        $this->assertNull($cleared->json('data.barcode'));
        $this->assertNull(DB::table('products')->where('id', $other->id)->value('barcode'));

        // Omitting barcode on a partial edit never resets it.
        $this->auth($token)->patchJson("/api/admin/products/{$other->id}/details", ['barcode' => '0005555'])->assertOk();
        $this->auth($token)->patchJson("/api/admin/products/{$other->id}/details", ['category' => 'food'])->assertOk();
        $this->assertSame('0005555', DB::table('products')->where('id', $other->id)->value('barcode'));
    }

    public function test_pos_spec_66_rejects_duplicate_barcode_and_database_enforces_case_sensitive_uniqueness(): void
    {
        $token = $this->token();
        Product::factory()->create(['barcode' => 'ABC-1']);

        $this->auth($token)->postJson('/api/admin/products', [
            'name' => 'Duplicate', 'sku' => 'DUP-1', 'price' => 100, 'barcode' => ' ABC-1 ',
        ])->assertUnprocessable()->assertJsonValidationErrors(['barcode']);

        $this->assertDatabaseCount('products', 1);
        $this->assertSame('ABC-1', Product::where('barcode', 'ABC-1')->value('barcode'));

        // Nullable unique values may repeat, while binary-different case is distinct.
        Product::factory()->create(['barcode' => null]);
        Product::factory()->create(['barcode' => null]);
        Product::factory()->create(['barcode' => 'abc-1']);
        $this->assertSame(2, Product::whereNull('barcode')->count());
        $this->assertSame(1, Product::where('barcode', 'abc-1')->count());

        $this->expectException(QueryException::class);
        DB::table('products')->insert([
            'name' => 'DB duplicate', 'sku' => 'DB-DUP', 'barcode' => 'ABC-1', 'price' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_pos_spec_67_exact_barcode_beats_sku_and_name_ambiguity_returns_choices(): void
    {
        $token = $this->token();
        $barcodeWinner = Product::factory()->create(['name' => 'Unique exact', 'sku' => 'SKU-A', 'barcode' => 'CODE-X']);
        Product::factory()->create(['name' => 'SKU collision', 'sku' => 'CODE-X', 'barcode' => null]);

        $this->auth($token)->getJson('/api/pos/lookup?code=CODE-X')
            ->assertOk()->assertJsonPath('data.match', 'barcode')
            ->assertJsonPath('data.product.id', $barcodeWinner->id)
            ->assertJsonPath('data.product.barcode', 'CODE-X')
            ->assertJsonPath('data.choices', []);

        Product::factory()->create(['name' => 'Mango Juice', 'sku' => 'M-1', 'barcode' => null]);
        Product::factory()->create(['name' => 'Mango Tea', 'sku' => 'M-2', 'barcode' => null]);
        $this->auth($token)->getJson('/api/pos/lookup?code=Mango')
            ->assertOk()->assertJsonPath('data.match', 'name')
            ->assertJsonPath('data.product', null)->assertJsonCount(2, 'data.choices');

        $finance = $this->token('finance');
        $this->auth($finance)->getJson('/api/pos/lookup?code=CODE-X')->assertForbidden();
        $outlet = $this->token('outlet');
        $this->auth($outlet)->getJson('/api/pos/lookup?code=CODE-X')->assertForbidden();
    }

    public function test_pos_spec_04_rejects_product_of_inactive_supplier_and_never_returns_it_as_addable(): void
    {
        $supplier = Supplier::factory()->create(['subscription_status' => 'inactive']);
        Product::factory()->create(['supplier_id' => $supplier->id, 'barcode' => '777', 'is_active' => true]);

        $this->auth($this->token())->getJson('/api/pos/lookup?code=777')
            ->assertUnprocessable()->assertJsonPath('message', 'Produk tidak tersedia')
            ->assertJsonMissingPath('data');
    }

    public function test_pos_spec_67_lookup_preserves_zeros_trims_edges_is_case_sensitive_and_ignores_empty(): void
    {
        $token = $this->token();
        $tea = Product::factory()->create(['name' => 'Teh Botol', 'sku' => 'Sku-Mixed', 'barcode' => '0123456789012']);

        $this->auth($token)->getJson('/api/pos/lookup?code='.urlencode("  0123456789012\n"))
            ->assertOk()->assertJsonPath('data.product.id', $tea->id)
            ->assertJsonPath('data.product.barcode', '0123456789012');
        // 123456789012 is a different opaque string: zeros are significant.
        $this->auth($token)->getJson('/api/pos/lookup?code=123456789012')->assertNotFound();

        $this->auth($token)->getJson('/api/pos/lookup?code=Sku-Mixed')
            ->assertOk()->assertJsonPath('data.match', 'sku')->assertJsonPath('data.product.id', $tea->id);
        // Exact SKU is case-sensitive; the fallback is name search, which finds nothing.
        $this->auth($token)->getJson('/api/pos/lookup?code=sku-mixed')->assertNotFound()
            ->assertJsonPath('message', 'Produk tidak ditemukan');

        // LIKE wildcards in typed input are literal, not patterns.
        $this->auth($token)->getJson('/api/pos/lookup?code='.urlencode('%'))->assertNotFound();

        $this->auth($token)->getJson('/api/pos/lookup?code=%20%20')->assertOk()
            ->assertJsonPath('data.product', null)->assertJsonPath('data.choices', []);
        $this->auth($token)->getJson('/api/pos/lookup')->assertOk()->assertJsonPath('data.product', null);
    }

    public function test_pos_spec_67_lookup_requires_kasir_edit_so_finance_and_unprivileged_roles_are_denied(): void
    {
        Product::factory()->create(['barcode' => '555']);

        $this->getJson('/api/pos/lookup?code=555')->assertUnauthorized();
        foreach (['finance', 'outlet', 'supplier', 'sales', 'driver'] as $role) {
            $this->auth($this->token($role))->getJson('/api/pos/lookup?code=555')->assertForbidden();
        }
        foreach (['admin', 'platformOwner'] as $role) {
            $this->auth($this->token($role))->getJson('/api/pos/lookup?code=555')->assertOk();
        }
        $this->assertFalse(config('pos.writes_enabled'));
    }
}
