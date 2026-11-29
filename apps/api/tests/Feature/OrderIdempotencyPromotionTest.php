<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\User;
use App\Services\OrderCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * P0 audit follow-up: the order replay identity must cover the promotion,
 * because promotion_id changes the discount and payable total. Same key with
 * a different promotion is a conflict; an identical retry still replays.
 */
class OrderIdempotencyPromotionTest extends TestCase
{
    use RefreshDatabase;

    private User $outletUser;
    private Outlet $outlet;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'jwt.secret' => base64_encode(hash('sha256', 'order-idem-promo-jwt', true)),
            'jwt.ttl' => 999999,
        ]);
        $this->outletUser = User::factory()->outlet()->create([
            'email' => 'idem-promo-outlet@ddp.test',
            'password' => Hash::make('password123'),
        ]);
        $this->outlet = Outlet::factory()->create([
            'user_id' => $this->outletUser->id,
            'is_active' => true,
        ]);
        $this->token = $this->postJson('/api/auth/login', [
            'email' => $this->outletUser->email,
            'password' => 'password123',
        ])->assertOk()->json('data.token');
    }

    private function submitOrder(array $payload): TestResponse
    {
        return $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->postJson('/api/orders', $payload);
    }

    private function promotion(): Promotion
    {
        return Promotion::factory()->active()->fixed()->create([
            'discount_value' => 1000,
            'min_order' => 0,
            'product_id' => null,
        ]);
    }

    private function product(): Product
    {
        return Product::factory()->create(['price' => 10000, 'stock_quantity' => 50, 'is_active' => true]);
    }

    public function test_same_key_with_added_promotion_conflicts_and_changes_nothing(): void
    {
        $product = $this->product();
        $promotion = $this->promotion();
        $items = [['product_id' => $product->id, 'quantity' => 2]];

        $first = $this->submitOrder(['items' => $items, 'idempotency_key' => 'idem-promo-add']);
        $first->assertCreated();
        $orderId = $first->json('data.id');
        $total = Order::findOrFail($orderId)->total_amount;

        $second = $this->submitOrder(['items' => $items, 'promotion_id' => $promotion->id, 'idempotency_key' => 'idem-promo-add']);

        $second->assertStatus(422)->assertJsonValidationErrors(['idempotency_key']);
        $this->assertDatabaseCount('orders', 1);
        $this->assertEquals($total, Order::findOrFail($orderId)->total_amount);
        $this->assertNull(Order::findOrFail($orderId)->promotion_id);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 48]);
    }

    public function test_same_key_with_removed_or_changed_promotion_conflicts(): void
    {
        $product = $this->product();
        $promoA = $this->promotion();
        $promoB = $this->promotion();
        $items = [['product_id' => $product->id, 'quantity' => 1]];

        $this->submitOrder(['items' => $items, 'promotion_id' => $promoA->id, 'idempotency_key' => 'idem-promo-chg'])
            ->assertCreated();

        $this->submitOrder(['items' => $items, 'idempotency_key' => 'idem-promo-chg'])
            ->assertStatus(422)->assertJsonValidationErrors(['idempotency_key']);
        $this->submitOrder(['items' => $items, 'promotion_id' => $promoB->id, 'idempotency_key' => 'idem-promo-chg'])
            ->assertStatus(422)->assertJsonValidationErrors(['idempotency_key']);

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 49]);
    }

    public function test_deleted_promotion_does_not_turn_omission_into_an_identical_retry(): void
    {
        $product = $this->product();
        $promotion = $this->promotion();
        $payload = ['items' => [['product_id' => $product->id, 'quantity' => 2]]];
        $first = $this->submitOrder($payload + ['promotion_id' => $promotion->id])->assertCreated();
        $promotion->delete();
        $this->assertNull(Order::findOrFail($first->json('data.id'))->promotion_id);

        $this->submitOrder($payload)->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 48]);
    }

    public function test_legacy_orders_with_item_only_or_null_hash_still_check_the_promotion(): void
    {
        $product = $this->product();
        $promotion = $this->promotion();
        $items = [['product_id' => $product->id, 'quantity' => 1]];
        $payload = ['items' => $items, 'promotion_id' => $promotion->id];

        foreach ([OrderCreationService::payloadFingerprint($items), null] as $index => $hash) {
            $request = $payload + ['idempotency_key' => "legacy-promo-$index"];
            $id = $this->submitOrder($request)->assertCreated()->json('data.id');
            Order::whereKey($id)->update(['idempotency_payload_hash' => $hash]);

            $this->submitOrder($request)->assertOk()->assertJsonPath('data.id', $id);
            $this->submitOrder(array_diff_key($request, ['promotion_id' => true]))
                ->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        }

        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 48]);
    }

    public function test_identical_retry_with_promotion_still_replays_same_order(): void
    {
        $product = $this->product();
        $promotion = $this->promotion();
        $payload = [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'promotion_id' => $promotion->id,
            'idempotency_key' => 'idem-promo-same',
        ];

        $first = $this->submitOrder($payload);
        $first->assertCreated();

        $this->submitOrder($payload)->assertOk()->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 48]);
    }
}
