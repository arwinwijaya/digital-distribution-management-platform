<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Territory;
use App\Models\User;
use App\Services\AuthService;
use App\Services\WhatsAppSenderResolver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Feature\Support\PosTechnicalOutletFixtures;
use Tests\TestCase;

class PosTechnicalOutletTest extends TestCase
{
    use PosTechnicalOutletFixtures;

    private function snapshot(Outlet $seller): string
    {
        return json_encode([
            'seller' => DB::table('outlets')->where('id', $seller->id)->first(),
            'orders' => DB::table('orders')->where('outlet_id', $seller->id)->orderBy('id')->get()->toArray(),
            'invoices' => DB::table('invoices')->where('outlet_id', $seller->id)->orderBy('id')->get()->toArray(),
            'payments' => DB::table('payments')->where('outlet_id', $seller->id)->orderBy('id')->get()->toArray(),
        ], JSON_THROW_ON_ERROR);
    }

    public function test_pos_spec_56_selector_excludes_technical_seller_but_keeps_ordinary_outlet(): void
    {
        [$seller] = $this->sellerWithLedger();
        $ordinary = $this->outlet('Ordinary B2B outlet');
        $admin = User::factory()->admin()->create();
        $response = $this->adminRequest($admin)->getJson('/api/admin/outlets');
        $response->assertOk();
        $this->assertContains($ordinary->id, collect($response->json('data'))->pluck('id')->all());
        $this->assertNotContains($seller->id, collect($response->json('data'))->pluck('id')->all());
        $this->assertSame([$ordinary->id], Outlet::nonTechnical()->pluck('id')->all());
    }

    public function test_pos_spec_56_sales_selectors_and_order_validation_reject_the_seller(): void
    {
        [$seller] = $this->sellerWithLedger();
        $territory = Territory::create(['name' => 'POS isolation', 'code' => 'POS-ISOLATION']);
        // Make the seller otherwise eligible, so the named scope is exercised.
        $seller->update(['territory_id' => $territory->id]);
        $ordinary = $this->outlet('Ordinary');
        $ordinary->update(['territory_id' => $territory->id]);
        $sales = User::factory()->sales()->create(['territory_id' => $territory->id]);
        $product = Product::factory()->create();

        $this->withToken(app(AuthService::class)->createToken($sales)['token']);
        $this->getJson('/api/sales/outlets')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ordinary->id);
        $items = [['product_id' => $product->id, 'quantity' => 1]];
        $this->postJson('/api/sales/orders', ['outlet_id' => $seller->id, 'items' => $items])
            ->assertUnprocessable()->assertJsonValidationErrors('outlet_id');
        $this->postJson('/api/sales/orders', ['outlet_id' => $ordinary->id, 'items' => $items])
            ->assertCreated()->assertJsonPath('data.outlet_id', $ordinary->id);
    }

    public function test_pos_spec_56_admin_outlet_logic_rejects_the_seller(): void
    {
        [$seller] = $this->sellerWithLedger();
        $before = $this->snapshot($seller);
        $ordinary = $this->outlet('Ordinary');
        $territory = Territory::create(['name' => 'POS isolation', 'code' => 'POS-ISOLATION']);
        $product = Product::factory()->create();
        $this->adminRequest(User::factory()->admin()->create());

        foreach (['orders', 'summary', 'credit-limit'] as $path) {
            $this->getJson("/api/admin/outlets/{$seller->id}/{$path}")->assertNotFound();
            $this->getJson("/api/admin/outlets/{$ordinary->id}/{$path}")->assertOk();
        }
        $this->patchJson("/api/admin/outlets/{$seller->id}", ['name' => 'Changed'])->assertNotFound();
        $this->putJson("/api/admin/outlets/{$seller->id}/credit-limit", ['limit_amount' => 100])->assertNotFound();
        $this->putJson("/api/admin/outlets/{$ordinary->id}/credit-limit", ['limit_amount' => 100])->assertOk();
        $this->postJson("/api/admin/territories/{$territory->id}/assign", ['outlet_id' => $seller->id])->assertUnprocessable()->assertJsonValidationErrors('outlet_id');
        $this->postJson("/api/admin/territories/{$territory->id}/assign", ['outlet_id' => $ordinary->id])->assertOk();
        $this->getJson("/api/ai/recommendations?outlet_id={$seller->id}")
            ->assertUnprocessable()->assertJsonValidationErrors('outlet_id');
        $this->getJson("/api/ai/recommendations?outlet_id={$ordinary->id}")->assertOk();

        $requests = [
            '/api/admin/recommendation-actions' => [
                'type' => 'draft_order',
                'idempotency_key' => 'pos-seller-action',
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ],
            '/api/admin/measurement/events' => [
                'event_uuid' => 'pos-seller-measurement',
                'event_type' => 'displayed',
                'product_id' => $product->id,
                'occurred_at' => now()->toDateTimeString(),
            ],
        ];
        foreach ($requests as $path => $payload) {
            $this->postJson($path, $payload + ['outlet_id' => $seller->id])
                ->assertUnprocessable()->assertJsonValidationErrors('outlet_id');
            $this->postJson($path, $payload + ['outlet_id' => $ordinary->id])->assertCreated();
        }
        $this->assertSame($before, $this->snapshot($seller));
    }

    public function test_pos_spec_56_provisioner_is_idempotent_and_creates_an_inert_registered_seller(): void
    {
        $this->artisan('pos:provision-seller')->assertSuccessful();
        $this->artisan('pos:provision-seller')->assertSuccessful();

        $seller = Outlet::query()->posSeller()->sole();
        $this->assertFalse($seller->is_active);
        $this->assertNull($seller->territory_id);
        $this->assertSame(Outlet::POS_SELLER_PLACEHOLDER_PHONE, $seller->phone);
        $this->assertSame(1, DB::table('pos_seller_outlets')->where('outlet_id', $seller->id)->count());
        $this->assertSame(['outlet_id' => $seller->id], ['outlet_id' => DB::table('pos_seller_outlets')->value('outlet_id')]);
        $this->assertNotContains($seller->id, Outlet::nonTechnical()->pluck('id')->all());
        $this->assertSame(['outlet' => null, 'ambiguous' => false], app(WhatsAppSenderResolver::class)->resolve($seller->phone));
    }

    public function test_pos_spec_56_model_delete_rejects_registered_seller_without_changing_ledger(): void
    {
        [$seller] = $this->sellerWithLedger();
        $before = $this->snapshot($seller);
        $rejection = null;
        try {
            DB::transaction(fn () => $seller->delete());
        } catch (LogicException $exception) {
            $rejection = $exception;
        }
        $this->assertSame($before, $this->snapshot($seller), 'Eloquent deletion changed the seller ledger.');
        $this->assertInstanceOf(LogicException::class, $rejection);
    }

    public function test_pos_spec_56_raw_delete_restricts_registered_seller_and_preserves_ledger(): void
    {
        [$seller] = $this->sellerWithLedger();
        $before = $this->snapshot($seller);
        // A savepoint is required after a rejected statement on PostgreSQL.
        $rejection = null;
        try {
            DB::transaction(fn () => DB::table('outlets')->where('id', $seller->id)->delete());
        } catch (QueryException $exception) {
            $rejection = $exception;
        }
        $this->assertSame($before, $this->snapshot($seller), 'SQL deletion changed the seller ledger.');
        $this->assertInstanceOf(QueryException::class, $rejection);
        $this->assertContains($rejection->errorInfo[0], ['23000', '23503']);
    }

    public function test_pos_spec_56_ordinary_b2b_outlet_delete_keeps_existing_cascade_behavior(): void
    {
        $ordinary = $this->outlet('Ordinary');
        $order = Order::create(['order_id' => 'B2B-56-'.uniqid(), 'outlet_id' => $ordinary->id, 'status' => 'New', 'total_amount' => 1, 'idempotency_key' => uniqid('b2b-')]);
        $ordinary->delete();
        $this->assertDatabaseMissing('outlets', ['id' => $ordinary->id]);
        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
    }
}
