<?php

namespace Tests\Feature;

use App\Models\Outlet;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsPaymentMethodsTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $role = 'admin'): static
    {
        $user = User::factory()->{$role}()->create();

        return $this->withHeader('Authorization', 'Bearer '.app(AuthService::class)->createToken($user)['token']);
    }

    public function test_settings_persist_validate_audit_and_drive_pos_options(): void
    {
        $this->as()->getJson('/api/admin/settings')->assertOk()->assertJsonPath('data.receipt_default_paper', '80');

        $this->as()->patchJson('/api/admin/settings', ['company_name' => 'PT Maju Jaya', 'receipt_footer' => 'Sampai jumpa', 'receipt_default_paper' => '58'])
            ->assertOk()->assertJsonPath('data.company_name', 'PT Maju Jaya');
        $this->as()->patchJson('/api/admin/settings', ['receipt_default_paper' => 'legal'])->assertUnprocessable();
        $this->as()->patchJson('/api/admin/settings', ['company_name' => ''])->assertUnprocessable();
        $this->as()->patchJson('/api/admin/settings', ['secret_key' => 'x'])->assertOk();
        $this->assertDatabaseMissing('app_settings', ['key' => 'secret_key']);

        $this->as()->getJson('/api/pos/options')->assertOk()
            ->assertJsonPath('data.settings.company_name', 'PT Maju Jaya')
            ->assertJsonPath('data.settings.receipt_default_paper', '58');
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.updated']);

        foreach (['outlet', 'sales', 'finance', 'driver', 'supplier'] as $role) {
            $this->as($role)->patchJson('/api/admin/settings', ['company_name' => 'x'])->assertForbidden();
        }
    }

    public function test_payment_methods_crud_and_deactivation_is_enforced_by_payments_and_pos(): void
    {
        $this->assertSame(5, PaymentMethod::count());
        $created = $this->as()->postJson('/api/admin/payment-methods', ['code' => ' QRIS ', 'name' => 'QRIS', 'type' => 'other'])
            ->assertCreated()->assertJsonPath('data.code', 'qris');
        $this->as()->postJson('/api/admin/payment-methods', ['code' => 'qris', 'name' => 'dup', 'type' => 'other'])->assertUnprocessable();
        $this->as()->patchJson('/api/admin/payment-methods/'.$created->json('data.id'), ['code' => 'renamed'])->assertUnprocessable();
        $this->as()->patchJson('/api/admin/payment-methods/'.$created->json('data.id'), ['name' => 'QRIS Toko'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment_method.created']);

        // Deactivating a method makes the payments API and POS refuse it.
        $cash = PaymentMethod::where('code', 'cash')->first();
        $this->as()->patchJson("/api/admin/payment-methods/{$cash->id}", ['is_active' => false])->assertOk();
        config(['pos.writes_enabled' => true]);
        $seller = Outlet::factory()->create();
        $seller->is_pos_seller = true;
        $seller->save();
        $product = Product::factory()->create(['stock_quantity' => 3, 'price' => 1000]);
        $this->as()->postJson('/api/pos/checkout', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]], 'payment_method' => 'cash', 'amount_received' => '1000',
            'fulfillment' => 'handover', 'idempotency_key' => 'pm-1',
        ])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->assertSame(3, $product->fresh()->stock_quantity);
        $this->as()->postJson('/api/payments', ['order_id' => 1, 'amount' => '1.00', 'payment_method' => 'cash', 'idempotency_key' => 'pm-2'])
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method');

        foreach (['outlet', 'sales', 'finance'] as $role) {
            $this->as($role)->postJson('/api/admin/payment-methods', ['code' => 'zz', 'name' => 'z', 'type' => 'other'])->assertForbidden();
        }
    }
}
