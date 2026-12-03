<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * D3 / G-POS-02: optional walk-in buyer name and phone live in POS metadata (`pos_buyer_details`),
 * never in a customer entity, never on `orders`, never in the audit payload.
 */
class PosWalkInBuyerTest extends TestCase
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
    private function payload(Product $product, string $key = 'wk-1'): array
    {
        return [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash', 'amount_received' => '5000.00',
            'fulfillment' => 'handover', 'idempotency_key' => $key,
        ];
    }

    private function product(): Product
    {
        config(['pos.writes_enabled' => true]);
        $this->seller();

        return Product::factory()->create(['stock_quantity' => 10, 'price' => 5000]);
    }

    public function test_walk_in_name_and_phone_are_persisted_and_returned_without_creating_any_customer_or_outlet(): void
    {
        $product = $this->product();
        $outlets = Outlet::count();

        $this->as()->postJson('/api/pos/checkout', $this->payload($product) + ['walk_in_name' => '  Budi Santoso ', 'walk_in_phone' => '+62 812-3456-7890'])
            ->assertCreated()
            ->assertJsonPath('data.buyer.name', 'Budi Santoso')
            ->assertJsonPath('data.buyer.phone', '+62 812-3456-7890')
            ->assertJsonPath('data.buyer.type', 'walk_in')
            ->assertJsonMissingPath('data.buyer.id');

        $order = Order::where('source', 'pos')->firstOrFail();
        $this->assertNull($order->pos_buyer_outlet_id);
        $this->assertSame($outlets, Outlet::count(), 'walk-in capture must not create an outlet');
        $this->assertDatabaseHas('pos_buyer_details', ['order_id' => $order->id, 'walk_in_name' => 'Budi Santoso', 'walk_in_phone' => '+62 812-3456-7890']);

        $this->as()->getJson("/api/pos/transactions/{$order->id}/receipt")->assertOk()->assertJsonPath('data.buyer.name', 'Budi Santoso');
    }

    public function test_walk_in_fields_are_optional_and_default_buyer_is_unchanged(): void
    {
        $product = $this->product();

        $this->as()->postJson('/api/pos/checkout', $this->payload($product))
            ->assertCreated()
            ->assertJsonPath('data.buyer.name', 'Walk-in')
            ->assertJsonPath('data.buyer.type', 'walk_in');

        $this->assertSame(0, DB::table('pos_buyer_details')->count(), 'no metadata row when nothing was captured');
    }

    public function test_blank_values_are_treated_as_absent(): void
    {
        $product = $this->product();

        $this->as()->postJson('/api/pos/checkout', $this->payload($product) + ['walk_in_name' => '   ', 'walk_in_phone' => ''])->assertCreated();

        $this->assertSame(0, DB::table('pos_buyer_details')->count());
    }

    public function test_name_only_and_phone_only_are_each_accepted(): void
    {
        $product = $this->product();

        $this->as()->postJson('/api/pos/checkout', $this->payload($product, 'a') + ['walk_in_name' => 'Ani'])->assertCreated()->assertJsonPath('data.buyer.phone', null);
        $this->as()->postJson('/api/pos/checkout', $this->payload($product, 'b') + ['walk_in_phone' => '081234567890'])->assertCreated()->assertJsonPath('data.buyer.name', 'Walk-in');
    }

    public function test_walk_in_fields_are_rejected_when_an_existing_outlet_is_the_buyer(): void
    {
        $product = $this->product();
        $buyer = Outlet::factory()->create();

        $this->as()->postJson('/api/pos/checkout', $this->payload($product) + ['buyer_outlet_id' => $buyer->id, 'walk_in_name' => 'Budi'])
            ->assertStatus(422)->assertJsonValidationErrors(['walk_in_name']);

        $this->assertSame(0, Order::where('source', 'pos')->count());
        $this->assertSame(10, $product->fresh()->stock_quantity);
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_walk_in_values_are_rejected_without_any_write(array $extra, string $field): void
    {
        $product = $this->product();

        $this->as()->postJson('/api/pos/checkout', $this->payload($product) + $extra)->assertStatus(422)->assertJsonValidationErrors([$field]);

        $this->assertSame(0, Order::where('source', 'pos')->count());
        $this->assertSame(10, $product->fresh()->stock_quantity);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function invalidInputs(): array
    {
        return [
            'name too long' => [['walk_in_name' => str_repeat('a', 121)], 'walk_in_name'],
            'name not a string' => [['walk_in_name' => ['x']], 'walk_in_name'],
            'phone has letters' => [['walk_in_phone' => '08abc12345'], 'walk_in_phone'],
            'phone too short' => [['walk_in_phone' => '123'], 'walk_in_phone'],
            'phone too long' => [['walk_in_phone' => str_repeat('1', 41)], 'walk_in_phone'],
            'phone injection attempt' => [['walk_in_phone' => "0812'; DROP TABLE orders;--"], 'walk_in_phone'],
        ];
    }

    public function test_idempotent_replay_returns_the_same_receipt_without_a_second_metadata_row(): void
    {
        $product = $this->product();
        $user = User::factory()->admin()->create();
        $auth = ['Authorization' => 'Bearer '.app(AuthService::class)->createToken($user)['token']];
        $body = $this->payload($product, 'idem') + ['walk_in_name' => 'Budi', 'walk_in_phone' => '081234567890'];

        $this->postJson('/api/pos/checkout', $body, $auth)->assertCreated();
        $this->postJson('/api/pos/checkout', $body, $auth)->assertOk()->assertJsonPath('data.buyer.name', 'Budi');
        $this->assertSame(1, DB::table('pos_buyer_details')->count());
        $this->assertSame(1, Order::where('source', 'pos')->count());
        $this->assertSame(9, $product->fresh()->stock_quantity);
    }

    public function test_changed_walk_in_data_under_the_same_key_is_rejected_for_the_same_actor(): void
    {
        $product = $this->product();
        $user = User::factory()->admin()->create();
        $auth = ['Authorization' => 'Bearer '.app(AuthService::class)->createToken($user)['token']];
        $body = $this->payload($product, 'idem2') + ['walk_in_name' => 'Budi'];

        $this->postJson('/api/pos/checkout', $body, $auth)->assertCreated();
        $this->postJson('/api/pos/checkout', ['walk_in_name' => 'Someone Else'] + $body, $auth)->assertStatus(422)->assertJsonValidationErrors(['idempotency_key']);
        $this->assertSame(1, DB::table('pos_buyer_details')->count());
    }

    public function test_personal_data_is_kept_out_of_the_audit_log_the_history_list_and_the_orders_table(): void
    {
        $product = $this->product();

        $this->as()->postJson('/api/pos/checkout', $this->payload($product) + ['walk_in_name' => 'Budi Rahasia', 'walk_in_phone' => '081299990000'])->assertCreated();

        $audit = json_encode(AuditLog::query()->get()->toArray());
        $this->assertStringNotContainsString('Budi Rahasia', $audit);
        $this->assertStringNotContainsString('081299990000', $audit);
        $this->assertStringContainsString('walk_in', $audit);

        $history = $this->as()->getJson('/api/pos/transactions')->assertOk()->getContent();
        $this->assertStringNotContainsString('Budi Rahasia', $history);
        $this->assertStringNotContainsString('081299990000', $history);

        $order = json_encode(Order::where('source', 'pos')->firstOrFail()->toArray());
        $this->assertStringNotContainsString('Budi Rahasia', $order);
    }

    public function test_receipt_is_not_readable_without_the_kasir_permission(): void
    {
        $product = $this->product();
        $this->as()->postJson('/api/pos/checkout', $this->payload($product) + ['walk_in_name' => 'Budi'])->assertCreated();
        $order = Order::where('source', 'pos')->firstOrFail();

        $this->as('outlet')->getJson("/api/pos/transactions/{$order->id}/receipt")->assertForbidden();
    }
}
