<?php

namespace Tests\Feature;

use App\Models\MenuDefinition;
use App\Models\RoleMenuAccess;
use App\Models\User;
use App\Services\AuthService;
use Database\Seeders\RbacMatrixSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * RBAC catalog additions through Phase 10: AI, supply chain, invoice template,
 * and Kasir. Locks the catalog order and the AI/supply-chain default access.
 */
class RbacAiActionsCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_preserves_legacy_order(): void
    {
        $expectedKeys = [
            // The 21 legacy keys must remain in their established order.
            'dashboard',
            'orders',
            'products',
            'outlets',
            'marketplace',
            'payments',
            'delivery',
            'sales',
            'invoices',
            'worktree',
            'analytics',
            'data_intelligence',
            'operations',
            'admin_orders',
            'admin_products',
            'admin_users',
            'admin_promotions',
            'admin_sales_performance',
            'rbac_matrix',
            'field_ops',
            'driver_roster',
            // Phase 9 additions are appended in catalog order.
            'ai_actions',
            'ai_experiments',
            'supply_chain',
            'invoice_template',
            'kasir',
            'kasir_discount',
            'kasir_verify',
            'kasir_refund',
            'kasir_settings',
            'payments_verify',
            'payments_reverse',
        ];

        $this->assertSame($expectedKeys, MenuDefinition::keys());
        $this->assertCount(32, MenuDefinition::keys());
    }

    public function test_catalog_metadata_continues_sort_order_and_grouping(): void
    {
        $catalog = collect(MenuDefinition::CATALOG)->keyBy('key');

        // ai_actions: label "Aksi AI", group "analitik", sort 22
        $this->assertSame('Aksi AI', $catalog['ai_actions']['label']);
        $this->assertSame('analitik', $catalog['ai_actions']['group']);
        $this->assertSame(22, $catalog['ai_actions']['sort']);

        // ai_experiments: label "Eksperimen AI", group "analitik", sort 23
        $this->assertSame('Eksperimen AI', $catalog['ai_experiments']['label']);
        $this->assertSame('analitik', $catalog['ai_experiments']['group']);
        $this->assertSame(23, $catalog['ai_experiments']['sort']);

        // supply_chain: label "Rantai Pasok", group "operasional", sort 24
        $this->assertSame('Rantai Pasok', $catalog['supply_chain']['label']);
        $this->assertSame('operasional', $catalog['supply_chain']['group']);
        $this->assertSame(24, $catalog['supply_chain']['sort']);
    }

    public function test_seeder_persists_the_catalog_and_named_defaults(): void
    {
        $this->seed(RbacMatrixSeeder::class);

        $this->assertSame(32, MenuDefinition::count());
        $this->assertSame(RbacMatrixSeeder::expectedNonNoneCount(), RoleMenuAccess::where('level', '!=', 'none')->count());
    }

    public function test_default_access_levels_for_new_menus(): void
    {
        $this->seed(RbacMatrixSeeder::class);

        // ai_actions: platform_owner/admin edit, others none.
        $this->assertSame('edit', $this->level('platform_owner', 'ai_actions'));
        $this->assertSame('edit', $this->level('admin', 'ai_actions'));
        $this->assertSame('none', $this->level('outlet', 'ai_actions'));
        $this->assertSame('none', $this->level('supplier', 'ai_actions'));
        $this->assertSame('none', $this->level('sales', 'ai_actions'));
        $this->assertSame('none', $this->level('driver', 'ai_actions'));
        $this->assertSame('none', $this->level('finance', 'ai_actions'));

        // supply_chain: platform_owner/admin edit, others none.
        $this->assertSame('edit', $this->level('platform_owner', 'supply_chain'));
        $this->assertSame('edit', $this->level('admin', 'supply_chain'));
        $this->assertSame('none', $this->level('outlet', 'supply_chain'));
        $this->assertSame('none', $this->level('supplier', 'supply_chain'));
        $this->assertSame('none', $this->level('sales', 'supply_chain'));
        $this->assertSame('none', $this->level('driver', 'supply_chain'));
        $this->assertSame('none', $this->level('finance', 'supply_chain'));

        $this->assertSame(
            0,
            RoleMenuAccess::whereIn('role', ['outlet', 'supplier', 'sales', 'driver', 'finance'])
                ->whereIn('menu_key', ['ai_actions', 'supply_chain'])
                ->count(),
            'non-owner/admin roles must have no persisted rows for the new menus',
        );
    }

    public function test_matrix_endpoint_exposes_full_catalog_per_role(): void
    {
        $admin = User::factory()->admin()->create();
        $token = 'Bearer ' . app(AuthService::class)->createToken($admin)['token'];

        $response = $this->withHeader('Authorization', $token)
            ->getJson('/api/admin/rbac/matrix')
            ->assertOk();

        foreach ($response->json('data') as $role => $map) {
            $this->assertSame(MenuDefinition::keys(), array_keys($map), $role);
        }

        $this->assertSame('edit', $response->json('data.platform_owner.ai_actions'));
        $this->assertSame('edit', $response->json('data.admin.ai_actions'));
        $this->assertSame('none', $response->json('data.driver.ai_actions'));
        $this->assertSame('none', $response->json('data.finance.ai_actions'));

        $this->assertSame('edit', $response->json('data.platform_owner.supply_chain'));
        $this->assertSame('edit', $response->json('data.admin.supply_chain'));
        $this->assertSame('none', $response->json('data.driver.supply_chain'));
        $this->assertSame('none', $response->json('data.finance.supply_chain'));
    }

    public function test_seeder_is_idempotent_with_new_menus(): void
    {
        $this->seed(RbacMatrixSeeder::class);
        $menus = MenuDefinition::count();
        $cells = RoleMenuAccess::count();

        // T2 leaves the existing Phase 9 seeder behavior unchanged.
        RoleMenuAccess::where('role', 'platform_owner')
            ->where('menu_key', 'ai_actions')
            ->update(['level' => 'read']);
        $this->assertSame('read', $this->level('platform_owner', 'ai_actions'));

        $this->seed(RbacMatrixSeeder::class);

        $this->assertSame($menus, MenuDefinition::count());
        $this->assertSame($cells, RoleMenuAccess::count());
        $this->assertSame('edit', $this->level('platform_owner', 'ai_actions'));
    }

    private function level(string $role, string $menuKey): string
    {
        return RoleMenuAccess::where('role', $role)
            ->where('menu_key', $menuKey)
            ->value('level') ?? 'none';
    }
}