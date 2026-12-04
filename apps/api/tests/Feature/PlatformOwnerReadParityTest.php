<?php

namespace Tests\Feature;

use App\Models\Outlet;
use App\Models\Product;
use App\Models\RoleMenuAccess;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Checkpoint D (same defect class as BD-04): read endpoints behind `rbac:<menu>:read` re-checked a hardcoded `admin` role,
 * so `platform_owner` (a documented superset of admin, with the matrix permission) got 403 on Dasbor, Pesanan, Pengiriman,
 * Outlet and the analytics read surfaces. The matrix still decides access; the role never bypasses it; write paths are
 * governed separately by BD-07 (owner writes need `edit` on the governing menu); the read/write split is asserted below.
 */
class PlatformOwnerReadParityTest extends TestCase
{
    use RefreshDatabase;

    private const READ_ENDPOINTS = [
        '/api/admin/outlets',
        '/api/orders',
        '/api/admin/orders',
        '/api/sales/visits',
        '/api/deliveries',
        '/api/analytics/dashboard',
        '/api/admin/pipeline/status',
        '/api/admin/analytics/geographic',
        '/api/admin/territories',
        '/api/admin/analytics/suppliers',
        '/api/admin/analytics/stock-planning',
        '/api/admin/analytics/measurement/recommendations',
        '/api/admin/analytics/measurement/forecasts',
        '/api/credit-limit',
    ];

    private function asUser(User $user, string $url, string $method = 'getJson', array $body = [])
    {
        Cache::flush();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.app(AuthService::class)->createToken($user)['token']])->{$method}($url, $body);
    }

    public function test_platform_owner_reads_exactly_what_admin_reads_on_every_matrix_granted_read_endpoint(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->platformOwner()->create();

        foreach (self::READ_ENDPOINTS as $url) {
            $adminStatus = $this->asUser($admin, $url)->getStatusCode();
            $this->assertLessThan(500, $adminStatus, "$url admin");
            $this->assertSame($adminStatus, $this->asUser($owner, $url)->getStatusCode(), "$url: platform_owner must get the same answer as admin");
        }
    }

    public function test_order_detail_is_readable_by_the_owner_and_still_scoped_for_outlets(): void
    {
        $outletUser = User::factory()->outlet()->create();
        $outlet = Outlet::factory()->create(['user_id' => $outletUser->id, 'is_active' => true]);
        $otherUser = User::factory()->outlet()->create();
        Outlet::factory()->create(['user_id' => $otherUser->id, 'is_active' => true]);
        $product = Product::factory()->create(['price' => 1000, 'stock_quantity' => 50, 'is_active' => true]);
        $orderId = $this->asUser($outletUser, '/api/orders', 'postJson', ['items' => [['product_id' => $product->id, 'quantity' => 1]], 'idempotency_key' => 'pr-'.uniqid()])->assertCreated()->json('data.id');
        $owner = User::factory()->platformOwner()->create();

        $this->asUser($owner, "/api/orders/{$orderId}")->assertOk();
        $this->asUser($owner, "/api/admin/orders/{$orderId}")->assertOk();
        $this->asUser($outletUser, "/api/orders/{$orderId}")->assertOk();
        // Another outlet's order is not found (the query is outlet-scoped), which is the existing contract.
        $this->asUser($otherUser, "/api/orders/{$orderId}")->assertNotFound();
        $this->assertSame($outlet->id, $outlet->fresh()->id);
    }

    public function test_the_matrix_still_decides_and_other_roles_stay_denied(): void
    {
        RoleMenuAccess::query()->updateOrCreate(['role' => 'platform_owner', 'menu_key' => 'analytics'], ['level' => RoleMenuAccess::LEVEL_NONE]);
        $owner = User::factory()->platformOwner()->create();

        $this->asUser($owner, '/api/analytics/dashboard')->assertForbidden();

        foreach (['sales', 'driver', 'supplier', 'finance'] as $role) {
            $this->asUser(User::factory()->{$role}()->create(), '/api/admin/analytics/geographic')->assertForbidden();
        }
        $this->asUser(User::factory()->outlet()->create(), '/api/admin/territories')->assertForbidden();
    }

    public function test_owner_reads_operational_readiness_like_admin_and_loses_it_with_the_matrix(): void
    {
        config(['pre_pilot.enabled' => true]);
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->platformOwner()->create();

        foreach (['/api/admin/operations/readiness', '/api/admin/operations/issues'] as $url) {
            $this->assertSame($this->asUser($admin, $url)->getStatusCode(), $this->asUser($owner, $url)->getStatusCode(), $url);
            $this->assertNotSame(403, $this->asUser($owner, $url)->getStatusCode(), $url);
        }

        \App\Models\RoleMenuAccess::query()->updateOrCreate(['role' => 'platform_owner', 'menu_key' => 'operations'], ['level' => 'none']);
        $this->asUser($owner, '/api/admin/operations/readiness')->assertForbidden();
    }

    public function test_a_read_grant_never_implies_write_for_the_owner(): void
    {
        // BD-07: write authority needs `edit` on the governing menu (see PlatformOwnerWriteAuthorizationTest).
        $owner = User::factory()->platformOwner()->create();
        \App\Models\RoleMenuAccess::query()->updateOrCreate(['role' => 'platform_owner', 'menu_key' => 'analytics'], ['level' => 'read']);

        $this->asUser($owner, '/api/admin/territories')->assertOk();
        $this->asUser($owner, '/api/admin/territories', 'postJson', ['name' => 'T-owner'])->assertForbidden();
    }
}
