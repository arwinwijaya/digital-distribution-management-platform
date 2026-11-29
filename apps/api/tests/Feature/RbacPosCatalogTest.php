<?php

namespace Tests\Feature;

use App\Models\MenuDefinition;
use App\Models\RoleMenuAccess;
use App\Models\User;
use App\Services\AuthService;
use Database\Seeders\RbacMatrixSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RbacPosCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const POS_KEYS = ['kasir', 'kasir_discount', 'kasir_verify', 'kasir_refund', 'kasir_settings'];

    private const POS_LEVELS = [
        'platform_owner' => ['edit', 'edit', 'edit', 'edit', 'edit'],
        'admin' => ['edit', 'edit', 'edit', 'edit', 'edit'],
        'outlet' => ['none', 'none', 'none', 'none', 'none'],
        'supplier' => ['none', 'none', 'none', 'none', 'none'],
        'sales' => ['none', 'none', 'none', 'none', 'none'],
        'driver' => ['none', 'none', 'none', 'none', 'none'],
        'finance' => ['read', 'none', 'none', 'none', 'none'],
    ];

    public function test_pos_t02_boundary_1_seed_and_real_endpoint_expose_exact_pos_defaults(): void
    {
        // Start with the existing catalog but no POS rows, so the base TestCase
        // seeding cannot mask a missing POS entry in the seeder under test.
        MenuDefinition::whereIn('key', self::POS_KEYS)->delete();
        $this->seed(RbacMatrixSeeder::class);

        $admin = User::factory()->admin()->create();
        $token = 'Bearer '.app(AuthService::class)->createToken($admin)['token'];
        $data = $this->withHeader('Authorization', $token)
            ->getJson('/api/admin/rbac/matrix')
            ->assertOk()
            ->json('data');

        $this->assertSame(array_keys(self::POS_LEVELS), array_keys($data));
        $this->assertSame(30, MenuDefinition::count());
        $this->assertSame(MenuDefinition::keys(), MenuDefinition::orderBy('sort_order')->pluck('key')->all());
        $this->assertFalse(config('pos.writes_enabled'));

        $this->assertPosDefaultsInDatabase();
        foreach (self::POS_LEVELS as $role => $levels) {
            $this->assertSame(MenuDefinition::keys(), array_keys($data[$role]));
            $this->assertSame(array_combine(self::POS_KEYS, $levels), array_intersect_key($data[$role], array_flip(self::POS_KEYS)), $role);
        }
    }

    public function test_pos_t02_boundary_1_migration_provisions_only_pos_and_preserves_existing_cells(): void
    {
        MenuDefinition::whereIn('key', self::POS_KEYS)->delete();
        RoleMenuAccess::where('role', 'sales')->where('menu_key', 'products')->update(['level' => 'edit']);
        RoleMenuAccess::where('role', 'driver')->where('menu_key', 'delivery')->delete();
        $legacyMenus = MenuDefinition::orderBy('key')->get()->toArray();
        $legacyCells = $this->legacyCells();

        $migration = require database_path('migrations/2026_11_29_000002_provision_pos_rbac.php');
        $migration->up();

        $this->assertSame($legacyMenus, MenuDefinition::whereNotIn('key', self::POS_KEYS)->orderBy('key')->get()->toArray());
        $this->assertSame($legacyCells, $this->legacyCells());
        $this->assertSame(MenuDefinition::keys(), MenuDefinition::orderBy('sort_order')->pluck('key')->all());
        $this->assertPosDefaultsInDatabase();

        // An already provisioned grant can have been changed by an operator.
        RoleMenuAccess::where('role', 'admin')->where('menu_key', 'kasir')->update(['level' => 'read']);
        RoleMenuAccess::where('role', 'admin')->where('menu_key', 'kasir_refund')->delete();
        $migration->up();
        $this->assertCustomizedPosGrantsSurvive();
        $this->assertSame($legacyCells, $this->legacyCells());

        $this->seed(RbacMatrixSeeder::class);
        $this->assertCustomizedPosGrantsSurvive();
    }

    private function assertCustomizedPosGrantsSurvive(): void
    {
        $this->assertDatabaseHas('role_menu_access', ['role' => 'admin', 'menu_key' => 'kasir', 'level' => 'read']);
        $this->assertDatabaseMissing('role_menu_access', ['role' => 'admin', 'menu_key' => 'kasir_refund']);
    }

    private function legacyCells(): array
    {
        return RoleMenuAccess::whereNotIn('menu_key', self::POS_KEYS)->orderBy('role')->orderBy('menu_key')->get()->toArray();
    }

    private function assertPosDefaultsInDatabase(): void
    {
        $expected = [];
        foreach (self::POS_LEVELS as $role => $levels) {
            foreach (array_combine(self::POS_KEYS, $levels) as $key => $level) {
                if ($level !== 'none') {
                    $expected["{$role}:{$key}"] = $level;
                }
            }
        }

        $actual = RoleMenuAccess::whereIn('menu_key', self::POS_KEYS)
            ->get(['role', 'menu_key', 'level'])
            ->mapWithKeys(fn (RoleMenuAccess $cell) => ["{$cell->role}:{$cell->menu_key}" => $cell->level])
            ->all();

        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }
}
