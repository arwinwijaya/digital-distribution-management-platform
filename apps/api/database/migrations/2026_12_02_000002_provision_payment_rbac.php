<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Provisions the payment verification / reversal menu keys on databases that
 * already hold a customized RBAC matrix. Mirrors the POS provisioning migration:
 * existing keys (and any revocations) are never overwritten, and the default
 * grants are limited to platform_owner and admin.
 */
return new class extends Migration
{
    private const MENUS = [
        ['key' => 'payments_verify', 'label' => 'Verifikasi Pembayaran', 'group' => 'operasional', 'sort' => 31],
        ['key' => 'payments_reverse', 'label' => 'Reversal Pembayaran', 'group' => 'operasional', 'sort' => 32],
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $now = now();
            foreach (self::MENUS as $menu) {
                $created = DB::table('menu_definitions')->insertOrIgnore([
                    'key' => $menu['key'], 'label' => $menu['label'], 'group' => $menu['group'],
                    'sort_order' => $menu['sort'], 'created_at' => $now, 'updated_at' => $now,
                ]);
                if ($created === 0) {
                    continue;
                }
                foreach (['platform_owner', 'admin'] as $role) {
                    DB::table('role_menu_access')->insert([
                        'role' => $role, 'menu_key' => $menu['key'], 'level' => 'edit', 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        // Preserve customized matrix cells on rollback; hide the actions via RBAC instead.
    }
};
