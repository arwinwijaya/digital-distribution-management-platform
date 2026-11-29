<?php

namespace Tests\Feature;

use App\Models\Outlet;
use App\Models\Product;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PosTechnicalOutletBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_pos_spec_56_admin_cannot_read_technical_seller_payment_terms(): void
    {
        $seller = $this->technicalSeller();

        $this->withUserToken(User::factory()->admin()->create())
            ->getJson($this->paymentTermsUrl($seller))
            ->assertNotFound();
    }

    #[DataProvider('paymentTermsUpdates')]
    public function test_pos_spec_56_technical_seller_payment_terms_cannot_be_updated(string $method, string $role): void
    {
        $seller = $this->technicalSeller();

        $this->withUserToken(User::factory()->create(['role' => $role]))
            ->json($method, $this->paymentTermsUrl($seller), ['payment_term_days' => 45])
            ->assertNotFound();
        $this->assertDatabaseHas('outlets', ['id' => $seller->id, 'payment_term_days' => 14]);
    }

    public function test_pos_spec_56_admin_can_read_ordinary_outlet_payment_terms(): void
    {
        $outlet = Outlet::factory()->create(['payment_term_days' => 30]);

        $this->withUserToken(User::factory()->admin()->create())
            ->getJson($this->paymentTermsUrl($outlet))
            ->assertOk()->assertExactJson($this->paymentTermsResponse($outlet, 30));
    }

    #[DataProvider('paymentTermsUpdates')]
    public function test_pos_spec_56_ordinary_outlet_payment_terms_can_be_updated(string $method, string $role): void
    {
        $outlet = Outlet::factory()->create(['payment_term_days' => 30]);

        $this->withUserToken(User::factory()->create(['role' => $role]))
            ->json($method, $this->paymentTermsUrl($outlet), ['payment_term_days' => 45])
            ->assertOk()->assertExactJson($this->paymentTermsResponse($outlet, 45));
        $this->assertDatabaseHas('outlets', ['id' => $outlet->id, 'payment_term_days' => 45]);
    }

    public static function paymentTermsUpdates(): array
    {
        return [
            'admin PUT' => ['PUT', 'admin'],
            'owner POST alias' => ['POST', 'platform_owner'],
        ];
    }

    public function test_pos_spec_56_outlet_user_cannot_read_or_update_payment_terms(): void
    {
        $user = User::factory()->outlet()->create();
        $outlet = Outlet::factory()->create(['user_id' => $user->id, 'payment_term_days' => 30]);
        $this->withUserToken($user);

        $this->getJson($this->paymentTermsUrl($outlet))->assertForbidden();
        $this->putJson($this->paymentTermsUrl($outlet), ['payment_term_days' => 45])->assertForbidden();
        $this->assertDatabaseHas('outlets', ['id' => $outlet->id, 'payment_term_days' => 30]);
    }

    public function test_pos_spec_56_sales_visit_rejects_technical_seller_without_creating_a_visit(): void
    {
        $seller = $this->technicalSeller();

        $this->withUserToken(User::factory()->sales()->create())
            ->postJson('/api/sales/visits', ['outlet_id' => $seller->id, 'visit_date' => '2026-11-29'])
            ->assertUnprocessable()->assertJsonValidationErrors('outlet_id');
        $this->assertDatabaseCount('sales_visits', 0);
    }

    #[DataProvider('malformedTechnicalOutletIds')]
    public function test_pos_spec_56_sales_orders_validate_malformed_outlet_ids_without_database_errors(string $outletId): void
    {
        $product = Product::factory()->create();
        $this->withUserToken(User::factory()->sales()->create())
            ->postJson('/api/sales/orders', [
                'outlet_id' => $outletId,
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('outlet_id');
        $this->assertDatabaseCount('orders', 0);
    }

    public static function malformedTechnicalOutletIds(): array
    {
        return [
            'non-integer text' => ['not-an-id'],
            'decimal string' => ['1.5'],
            'exponent string' => ['1e3'],
            'integer overflow string' => ['9223372036854775808'],
            'zero string' => ['0'],
            'negative integer string' => ['-1'],
            'large in-range integer string' => ['9223372036854775807'],
        ];
    }

    public function test_pos_spec_56_sales_order_rejects_technical_seller_id_as_signed_integer_string(): void
    {
        $seller = $this->technicalSeller();
        $product = Product::factory()->create();

        $this->withUserToken(User::factory()->sales()->create())
            ->postJson('/api/sales/orders', [
                'outlet_id' => '+'.$seller->id,
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.outlet_id.0', 'The selected outlet does not exist.');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_pos_spec_56_sales_visit_accepts_and_persists_ordinary_outlet(): void
    {
        $outlet = Outlet::factory()->create();
        $sales = User::factory()->sales()->create();
        $payload = ['outlet_id' => $outlet->id, 'visit_date' => '2026-11-29'];

        $response = $this->withUserToken($sales)->postJson('/api/sales/visits', $payload);
        $response->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.outlet.id', $outlet->id)
            ->assertJsonPath('data.status', 'planned');
        $this->assertDatabaseHas('sales_visits', $payload + [
            'id' => $response->json('data.id'),
            'sales_user_id' => $sales->id,
        ]);
    }

    public function test_pos_spec_56_sales_visits_keep_existing_outlet_id_validation(): void
    {
        $this->withUserToken(User::factory()->sales()->create());

        foreach (['not-an-id', 0] as $outletId) {
            $this->postJson('/api/sales/visits', ['outlet_id' => $outletId, 'visit_date' => '2026-11-29'])
                ->assertUnprocessable()->assertJsonValidationErrors('outlet_id');
        }
        $this->assertDatabaseCount('sales_visits', 0);
    }

    private function technicalSeller(): Outlet
    {
        $seller = Outlet::factory()->create([
            'phone' => Outlet::POS_SELLER_PLACEHOLDER_PHONE,
            'is_active' => false,
            'payment_term_days' => 14,
        ]);
        $seller->forceFill(['is_pos_seller' => true])->save();
        DB::table('pos_seller_outlets')->insert(['outlet_id' => $seller->id]);

        return $seller;
    }

    private function withUserToken(User $user): static
    {
        return $this->withToken(app(AuthService::class)->createToken($user)['token']);
    }

    private function paymentTermsUrl(Outlet $outlet): string
    {
        return "/api/admin/outlets/{$outlet->id}/payment-terms";
    }

    private function paymentTermsResponse(Outlet $outlet, int $days): array
    {
        return ['status' => 'success', 'data' => ['outlet_id' => $outlet->id, 'payment_term_days' => $days]];
    }
}
