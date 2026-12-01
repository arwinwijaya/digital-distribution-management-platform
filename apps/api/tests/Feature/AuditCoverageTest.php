<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Audit events for admin/finance changes that previously left no central trace. */
class AuditCoverageTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $role = 'admin'): static
    {
        $user = User::factory()->{$role}()->create();

        return $this->withHeader('Authorization', 'Bearer '.app(AuthService::class)->createToken($user)['token']);
    }

    public function test_credit_limit_role_promotion_product_and_invoice_changes_are_audited(): void
    {
        $outlet = Outlet::factory()->create();
        $this->as()->putJson("/api/admin/outlets/{$outlet->id}/credit-limit", ['limit_amount' => '5000000.00'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'credit_limit.updated', 'entity_id' => (string) $outlet->id]);

        $target = User::factory()->sales()->create();
        $this->as('platformOwner')->patchJson("/api/admin/users/{$target->id}/role", ['role' => 'finance'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.role_assigned', 'entity_id' => (string) $target->id]);

        $promo = $this->as()->postJson('/api/admin/promotions', [
            'name' => 'Promo Audit', 'discount_type' => 'percentage', 'discount_value' => 10, 'min_order' => 0,
            'start_date' => now()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
        ])->assertCreated();
        $this->assertDatabaseHas('audit_logs', ['action' => 'promotion.created', 'entity_id' => (string) $promo->json('data.id')]);

        $product = Product::factory()->create(['stock_quantity' => 5, 'price' => 1000]);
        $this->as()->deleteJson("/api/admin/products/{$product->id}")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.deactivated', 'entity_id' => (string) $product->id]);

        $buyer = User::factory()->outlet()->create();
        Outlet::factory()->create(['user_id' => $buyer->id]);
        $buyerAuth = ['Authorization' => 'Bearer '.app(AuthService::class)->createToken($buyer)['token']];
        $live = Product::factory()->create(['stock_quantity' => 5, 'price' => 1000]);
        $order = $this->withHeaders($buyerAuth)->postJson('/api/orders', ['items' => [['product_id' => $live->id, 'quantity' => 1]], 'idempotency_key' => 'cov-1'])->assertCreated();
        $this->as('admin')->putJson('/api/orders/'.$order->json('data.id').'/approve')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'invoice.created']);
        $this->assertSame(1, AuditLog::where('action', 'invoice.created')->count());
    }
}
