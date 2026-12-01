<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Reference data for the RBAC menu matrix.
 *
 * `key` is the string primary key shared with `role_menu_access.menu_key`
 * and with the frontend `NavItem.key`.
 */
class MenuDefinition extends Model
{
    /**
     * Canonical menu catalog in display order — the single source of truth for
     * the keys shared by the seeder, RbacMatrixService and the frontend.
     * Kept as a constant so the RBAC endpoints can render a full map even
     * where the seed has not run.
     *
     * @var list<array{key:string, label:string, group:string, sort:int}>
     */
    public const CATALOG = [
        ['key' => 'dashboard',              'label' => 'Dasbor',            'group' => 'operasional', 'sort' => 1],
        ['key' => 'orders',                 'label' => 'Pesanan',           'group' => 'operasional', 'sort' => 2],
        ['key' => 'products',               'label' => 'Produk',            'group' => 'operasional', 'sort' => 3],
        ['key' => 'outlets',                'label' => 'Outlet',            'group' => 'operasional', 'sort' => 4],
        ['key' => 'marketplace',            'label' => 'Marketplace',       'group' => 'operasional', 'sort' => 5],
        ['key' => 'payments',               'label' => 'Pembayaran',        'group' => 'operasional', 'sort' => 6],
        ['key' => 'delivery',               'label' => 'Pengiriman',        'group' => 'operasional', 'sort' => 7],
        ['key' => 'sales',                  'label' => 'Sales',             'group' => 'operasional', 'sort' => 8],
        ['key' => 'invoices',               'label' => 'Invoice',           'group' => 'operasional', 'sort' => 9],
        ['key' => 'worktree',               'label' => 'Worktree',          'group' => 'operasional', 'sort' => 10],
        ['key' => 'analytics',              'label' => 'Analitik',          'group' => 'analitik',    'sort' => 11],
        ['key' => 'data_intelligence',      'label' => 'Data Intelligence', 'group' => 'analitik',    'sort' => 12],
        ['key' => 'operations',             'label' => 'Operasi',           'group' => 'analitik',    'sort' => 13],
        ['key' => 'admin_orders',           'label' => 'Approval Pesanan',  'group' => 'admin',       'sort' => 14],
        ['key' => 'admin_products',         'label' => 'Harga Produk',      'group' => 'admin',       'sort' => 15],
        ['key' => 'admin_users',            'label' => 'Kelola Pengguna',   'group' => 'admin',       'sort' => 16],
        ['key' => 'admin_promotions',       'label' => 'Kelola Promosi',    'group' => 'admin',       'sort' => 17],
        ['key' => 'admin_sales_performance','label' => 'Performa Sales',    'group' => 'admin',       'sort' => 18],
        ['key' => 'rbac_matrix',            'label' => 'Kelola Akses',      'group' => 'admin',       'sort' => 19],
        ['key' => 'field_ops',              'label' => 'Operasi Lapangan',  'group' => 'operasional', 'sort' => 20],
        ['key' => 'driver_roster',          'label' => 'Roster Driver',     'group' => 'admin',       'sort' => 21],
        ['key' => 'ai_actions',              'label' => 'Aksi AI',             'group' => 'analitik',    'sort' => 22],
        ['key' => 'ai_experiments',            'label' => 'Eksperimen AI',       'group' => 'analitik',    'sort' => 23],
        ['key' => 'supply_chain',              'label' => 'Rantai Pasok',        'group' => 'operasional', 'sort' => 24],
        ['key' => 'invoice_template',          'label' => 'Template Invoice',    'group' => 'admin',       'sort' => 25],
        ['key' => 'kasir',                     'label' => 'Kasir',               'group' => 'operasional', 'sort' => 26],
        ['key' => 'kasir_discount',            'label' => 'Diskon Kasir',        'group' => 'operasional', 'sort' => 27],
        ['key' => 'kasir_verify',              'label' => 'Verifikasi Kasir',    'group' => 'operasional', 'sort' => 28],
        ['key' => 'kasir_refund',              'label' => 'Refund Kasir',        'group' => 'operasional', 'sort' => 29],
        ['key' => 'kasir_settings',            'label' => 'Pengaturan Kasir',    'group' => 'operasional', 'sort' => 30],
        ['key' => 'payments_verify',           'label' => 'Verifikasi Pembayaran', 'group' => 'operasional', 'sort' => 31],
        ['key' => 'payments_reverse',          'label' => 'Reversal Pembayaran', 'group' => 'operasional', 'sort' => 32],
    ];

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'key',
        'label',
        'group',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    public function access(): HasMany
    {
        return $this->hasMany(RoleMenuAccess::class, 'menu_key', 'key');
    }

    /**
     * All menu keys in display order.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_column(self::CATALOG, 'key');
    }
}
