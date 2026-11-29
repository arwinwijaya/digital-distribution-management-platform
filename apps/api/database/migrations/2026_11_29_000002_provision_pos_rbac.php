<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const POS_MENUS = [
        ['key' => 'kasir', 'label' => 'Kasir', 'group' => 'operasional', 'sort' => 26],
        ['key' => 'kasir_discount', 'label' => 'Diskon Kasir', 'group' => 'operasional', 'sort' => 27],
        ['key' => 'kasir_verify', 'label' => 'Verifikasi Kasir', 'group' => 'operasional', 'sort' => 28],
        ['key' => 'kasir_refund', 'label' => 'Refund Kasir', 'group' => 'operasional', 'sort' => 29],
        ['key' => 'kasir_settings', 'label' => 'Pengaturan Kasir', 'group' => 'operasional', 'sort' => 30],
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $now = now();

            foreach (self::POS_MENUS as $menu) {
                $created = DB::table('menu_definitions')->insertOrIgnore([
                    'key' => $menu['key'],
                    'label' => $menu['label'],
                    'group' => $menu['group'],
                    'sort_order' => $menu['sort'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                // An existing key may have customized or explicitly revoked grants.
                if ($created === 0) {
                    continue;
                }

                $roles = ['platform_owner' => 'edit', 'admin' => 'edit'];
                if ($menu['key'] === 'kasir') {
                    $roles['finance'] = 'read';
                }

                foreach ($roles as $role => $level) {
                    DB::table('role_menu_access')->insert([
                        'role' => $role,
                        'menu_key' => $menu['key'],
                        'level' => $level,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        // Preserve customized and historical matrix cells on rollback too.
        // Reversing this provisioned authorization state is deliberately
        // non-destructive; hide the menu / disable POS writes instead.
    }
};
