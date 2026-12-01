<?php

namespace Database\Seeders;

use App\Models\Product;
use App\Services\SettingsService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Browser E2E fixtures (QA-4). Fictional data only, and REFUSES to run unless the connected database is a throw-away
 * `ddp_e2e_<8 hex>` database, so it can never seed an operational or shared database.
 */
class E2eFixtureSeeder extends Seeder
{
    public function run(): void
    {
        $database = (string) DB::connection()->getDatabaseName();
        if (preg_match('/^ddp_e2e_[0-9a-f]{8}$/', $database) !== 1) {
            throw new RuntimeException("Refusing to seed E2E fixtures into '{$database}': not an isolated ddp_e2e_* database.");
        }

        $this->call(DatabaseSeeder::class);
        Artisan::call('pos:provision-seller');
        app(SettingsService::class)->update(['pos_delivery_fee_mode' => 'fixed', 'pos_delivery_fee_amount' => '15000'], null);

        foreach ([
            ['E2E-TEH', 'Teh Botol E2E', '000705662', 30000, 20],
            ['E2E-MIE', 'Mie Instan E2E', '8999999000011', 4500, 50],
            ['E2E-KOPI', 'Kopi Sachet E2E', null, 2000, 100],
        ] as [$sku, $name, $barcode, $price, $stock]) {
            Product::firstOrCreate(['sku' => $sku], ['name' => $name, 'barcode' => $barcode, 'price' => $price, 'stock_quantity' => $stock, 'is_active' => true]);
        }
    }
}
