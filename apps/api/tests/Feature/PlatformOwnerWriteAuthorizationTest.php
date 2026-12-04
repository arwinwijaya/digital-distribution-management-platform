<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CreditLimit;
use App\Models\DataPipelineRun;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\RoleMenuAccess;
use App\Models\Territory;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\DeliveryTestFixtures;
use Tests\TestCase;

/**
 * BD-07 (approved with restrictions): `platform_owner` may perform an administrative write ONLY when the RBAC matrix
 * grants it `edit` on the menu that governs the action. The role alone never bypasses the matrix (revoking takes effect
 * on the next request), admin behaviour is unchanged, other roles stay denied, and the operations the decision did not
 * list (recording a payment, proof/location capture, WhatsApp messaging) remain denied for the owner.
 */
class PlatformOwnerWriteAuthorizationTest extends TestCase
{
    use DeliveryTestFixtures;
    use RefreshDatabase;

    private function actAs(User $user, string $method, string $url, array $body = [])
    {
        Cache::flush();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.app(AuthService::class)->createToken($user)['token']])->{$method}($url, $body);
    }

    private function setLevel(string $role, string $menuKey, string $level): void
    {
        RoleMenuAccess::query()->updateOrCreate(['role' => $role, 'menu_key' => $menuKey], ['level' => $level]);
    }

    private function newOrder(string $suffix, string $status = 'New'): Order
    {
        $outlet = Outlet::factory()->create();
        $product = Product::factory()->create(['price' => 50000, 'stock_quantity' => 50, 'is_active' => true]);
        $order = Order::create([
            'order_id' => 'ORD-W-'.$suffix, 'outlet_id' => $outlet->id, 'status' => $status,
            'total_amount' => 50000, 'idempotency_key' => 'w-'.$suffix,
        ]);
        $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 50000, 'subtotal' => 50000]);

        return $order;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Order approval and cancellation
    // ---------------------------------------------------------------------------------------------------------------

    public function test_an_owner_with_the_matrix_permission_can_approve_and_cancel_orders_and_the_actor_is_audited(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $toApprove = $this->newOrder('A');
        $toCancel = $this->newOrder('B');

        $this->actAs($owner, 'putJson', "/api/orders/{$toApprove->id}/approve")->assertOk();
        $this->assertSame('Confirmed', $toApprove->fresh()->status);
        $this->actAs($owner, 'putJson', "/api/orders/{$toCancel->id}/cancel")->assertOk();
        $this->assertSame('Cancelled', $toCancel->fresh()->status);

        $this->assertTrue(AuditLog::query()->where('action', 'order.approved')->where('user_id', $owner->id)->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'order.cancelled')->where('user_id', $owner->id)->exists());
    }

    public function test_revoking_the_governing_permission_denies_the_owner_on_the_next_request_without_mutation(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $order = $this->newOrder('C');

        $this->setLevel('platform_owner', 'admin_orders', RoleMenuAccess::LEVEL_READ);
        $this->actAs($owner, 'putJson', "/api/orders/{$order->id}/approve")->assertForbidden();
        $this->assertSame('New', $order->fresh()->status);

        $this->setLevel('platform_owner', 'orders', RoleMenuAccess::LEVEL_READ);
        $this->actAs($owner, 'putJson', "/api/orders/{$order->id}/cancel")->assertForbidden();
        $this->assertSame('New', $order->fresh()->status);
    }

    public function test_admin_keeps_approval_and_cancellation(): void
    {
        $admin = User::factory()->admin()->create();
        $a = $this->newOrder('D');
        $b = $this->newOrder('E');

        $this->actAs($admin, 'putJson', "/api/orders/{$a->id}/approve")->assertOk();
        $this->actAs($admin, 'putJson', "/api/orders/{$b->id}/cancel")->assertOk();
    }

    public function test_other_roles_cannot_approve_or_cancel_orders(): void
    {
        $order = $this->newOrder('F');
        foreach ([User::factory()->finance()->create(), User::factory()->sales()->create(), User::factory()->outlet()->create(), User::factory()->driver()->create()] as $user) {
            $this->actAs($user, 'putJson', "/api/orders/{$order->id}/approve")->assertForbidden();
            $this->actAs($user, 'putJson', "/api/orders/{$order->id}/cancel")->assertForbidden();
        }
        $this->assertSame('New', $order->fresh()->status);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Delivery assignment and status
    // ---------------------------------------------------------------------------------------------------------------

    public function test_an_owner_can_assign_a_delivery_and_move_its_status(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $driver = User::factory()->driver()->create();
        $order = $this->newOrder('G', 'Confirmed');

        $id = $this->actAs($owner, 'postJson', '/api/deliveries', ['order_id' => $order->id, 'driver_id' => $driver->id])
            ->assertCreated()->json('data.id');
        $this->assertSame($owner->id, Delivery::findOrFail($id)->assigned_by_id);

        $this->actAs($owner, 'patchJson', "/api/deliveries/{$id}/status", ['status' => Delivery::IN_PROGRESS])->assertOk();
        $this->assertSame(Delivery::IN_PROGRESS, Delivery::findOrFail($id)->status);
    }

    public function test_delivery_writes_follow_the_matrix_for_the_owner(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $driver = User::factory()->driver()->create();
        $order = $this->newOrder('H', 'Confirmed');
        $this->setLevel('platform_owner', 'delivery', RoleMenuAccess::LEVEL_READ);

        $this->actAs($owner, 'postJson', '/api/deliveries', ['order_id' => $order->id, 'driver_id' => $driver->id])->assertForbidden();
        $this->assertSame(0, Delivery::query()->count());
    }

    public function test_an_owner_cannot_capture_proof_or_location_on_behalf_of_the_driver(): void
    {
        // Not part of the BD-07 list: field evidence stays with the assigned driver (or admin).
        $fixture = $this->createDeliveryFixture('ORD-W-PROOF', 'w-proof', Delivery::IN_PROGRESS);
        $owner = User::factory()->platformOwner()->create();

        $this->actAs($owner, 'postJson', "/api/deliveries/{$fixture['delivery']->id}/location", ['latitude' => -6.2, 'longitude' => 106.8])->assertForbidden();
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Territories, pipeline
    // ---------------------------------------------------------------------------------------------------------------

    public function test_an_owner_can_manage_territories_and_the_actor_is_audited(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $outlet = Outlet::factory()->create();

        $id = $this->actAs($owner, 'postJson', '/api/admin/territories', ['name' => 'Wilayah Utara'])->assertCreated()->json('data.id');
        $this->actAs($owner, 'patchJson', "/api/admin/territories/{$id}", ['name' => 'Wilayah Utara 2'])->assertOk();
        $this->actAs($owner, 'postJson', "/api/admin/territories/{$id}/assign", ['outlet_id' => $outlet->id])->assertOk();

        $this->assertSame($id, $outlet->fresh()->territory_id);
        $this->assertTrue(AuditLog::query()->where('action', 'territory.created')->where('user_id', $owner->id)->exists());
    }

    public function test_territory_writes_are_denied_when_the_owner_only_has_read(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $this->setLevel('platform_owner', 'analytics', RoleMenuAccess::LEVEL_READ);

        $this->actAs($owner, 'postJson', '/api/admin/territories', ['name' => 'Tidak Boleh'])->assertForbidden();
        $this->assertSame(0, Territory::query()->count());
    }

    public function test_the_pipeline_trigger_follows_the_matrix_for_the_owner(): void
    {
        DataPipelineRun::create([
            'run_uuid' => '00000000-0000-4000-8000-0000000000b1', 'status' => 'running', 'pipeline_version' => 'v1',
            'window_start' => '2026-09-13', 'window_end' => '2026-09-14', 'timezone' => 'Asia/Jakarta',
        ]);
        $owner = User::factory()->platformOwner()->create();

        // An active run answers 409: the request passed authorization and was refused by the business rule.
        $this->actAs($owner, 'postJson', '/api/admin/pipeline/manual-trigger')->assertStatus(409);

        $this->setLevel('platform_owner', 'data_intelligence', RoleMenuAccess::LEVEL_READ);
        $this->actAs($owner, 'postJson', '/api/admin/pipeline/manual-trigger')->assertForbidden();
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Credit limit, outlets
    // ---------------------------------------------------------------------------------------------------------------

    public function test_an_owner_can_set_a_credit_limit_and_the_change_is_audited_with_the_previous_value(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $outlet = Outlet::factory()->create();
        CreditLimit::create(['outlet_id' => $outlet->id, 'limit_amount' => '1000000.00']);

        $this->actAs($owner, 'putJson', "/api/admin/outlets/{$outlet->id}/credit-limit", ['limit_amount' => '2500000.00'])->assertOk();

        $this->assertSame('2500000.00', (string) CreditLimit::where('outlet_id', $outlet->id)->value('limit_amount'));
        $audit = AuditLog::query()->where('action', 'credit_limit.updated')->where('user_id', $owner->id)->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame('1000000.00', (string) ($audit->summary['previous_limit_amount'] ?? null));
    }

    public function test_credit_limit_writes_are_denied_to_finance_sales_outlet_and_an_owner_without_edit(): void
    {
        $outlet = Outlet::factory()->create();
        foreach ([User::factory()->finance()->create(), User::factory()->sales()->create(), User::factory()->outlet()->create()] as $user) {
            $this->actAs($user, 'putJson', "/api/admin/outlets/{$outlet->id}/credit-limit", ['limit_amount' => '9999999.00'])->assertForbidden();
        }
        $owner = User::factory()->platformOwner()->create();
        $this->setLevel('platform_owner', 'outlets', RoleMenuAccess::LEVEL_READ);
        $this->actAs($owner, 'putJson', "/api/admin/outlets/{$outlet->id}/credit-limit", ['limit_amount' => '9999999.00'])->assertForbidden();

        $this->assertSame(0, CreditLimit::query()->where('outlet_id', $outlet->id)->count());
    }

    public function test_an_owner_can_create_and_update_outlets_and_read_their_orders_and_summary(): void
    {
        $owner = User::factory()->platformOwner()->create();

        $id = $this->actAs($owner, 'postJson', '/api/admin/outlets', ['name' => 'Toko Baru', 'address' => 'Jl. Baru 1', 'phone' => '081234567890', 'city' => 'Jakarta', 'district' => 'Menteng', 'category' => Outlet::VALID_CATEGORIES[0], 'is_active' => true])
            ->assertCreated()->json('data.id');
        $this->actAs($owner, 'patchJson', "/api/admin/outlets/{$id}", ['name' => 'Toko Baru 2'])->assertOk();
        $this->actAs($owner, 'getJson', "/api/admin/outlets/{$id}/orders")->assertOk();
        $this->actAs($owner, 'getJson', "/api/admin/outlets/{$id}/summary")->assertOk();
        $this->actAs($owner, 'getJson', "/api/admin/outlets/{$id}/payment-terms")->assertOk();
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Role management and operations the decision did not authorize
    // ---------------------------------------------------------------------------------------------------------------

    public function test_role_assignment_stays_owner_only_and_an_owner_cannot_escalate_another_account_to_owner_through_finance_role(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $admin = User::factory()->admin()->create();
        $target = User::factory()->outlet()->create();

        $this->actAs($admin, 'patchJson', "/api/admin/users/{$target->id}/role", ['role' => 'finance'])->assertForbidden();
        $this->assertSame('outlet', $target->fresh()->role);

        // The finance-role endpoint can only ever grant `finance`; it can never create an owner or admin.
        $this->actAs($owner, 'postJson', "/api/admin/users/{$target->id}/finance-role")->assertSuccessful();
        $this->assertSame('finance', $target->fresh()->role);
        $this->actAs($owner, 'deleteJson', "/api/admin/users/{$target->id}/finance-role")->assertSuccessful();
        $this->assertNotContains($target->fresh()->role, ['platform_owner', 'admin']);
    }

    public function test_the_finance_role_endpoint_can_never_demote_an_admin_or_platform_owner_account(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->platformOwner()->create();
        $otherAdmin = User::factory()->admin()->create();

        foreach ([[$admin, $owner], [$admin, $otherAdmin], [$owner, $admin], [$owner, $owner]] as [$actor, $target]) {
            $this->actAs($actor, 'postJson', "/api/admin/users/{$target->id}/finance-role")->assertStatus(422);
        }
        $this->assertSame('platform_owner', $owner->fresh()->role);
        $this->assertSame('admin', $otherAdmin->fresh()->role);
    }

    public function test_the_finance_role_endpoints_deny_finance_sales_and_outlet_users(): void
    {
        $target = User::factory()->outlet()->create();
        foreach ([User::factory()->finance()->create(), User::factory()->sales()->create(), User::factory()->outlet()->create()] as $user) {
            $this->actAs($user, 'postJson', "/api/admin/users/{$target->id}/finance-role")->assertForbidden();
        }
        $this->assertSame('outlet', $target->fresh()->role);
    }

    public function test_recording_a_payment_for_an_order_is_not_granted_to_the_owner_by_this_decision(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $order = $this->newOrder('P', 'Delivered');

        $this->actAs($owner, 'postJson', '/api/payments', [
            'order_id' => $order->id, 'amount' => '1000.00', 'payment_method' => 'bank_transfer', 'idempotency_key' => 'bd07-pay-1',
        ])->assertForbidden();
    }

    public function test_whatsapp_order_notifications_are_not_granted_to_the_owner_by_this_decision(): void
    {
        $owner = User::factory()->platformOwner()->create();
        $order = $this->newOrder('Q', 'Confirmed');

        $this->actAs($owner, 'postJson', "/api/whatsapp/orders/{$order->id}/notification")->assertForbidden();
    }

    public function test_unauthenticated_requests_are_rejected_on_every_write_surface(): void
    {
        $order = $this->newOrder('R');
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        foreach ([
            ['putJson', "/api/orders/{$order->id}/approve"], ['putJson', "/api/orders/{$order->id}/cancel"],
            ['postJson', '/api/deliveries'], ['postJson', '/api/admin/territories'], ['postJson', '/api/admin/pipeline/manual-trigger'],
            ['putJson', '/api/admin/outlets/1/credit-limit'], ['postJson', '/api/admin/outlets'],
        ] as [$method, $url]) {
            $this->{$method}($url, [])->assertUnauthorized();
        }
    }
}
