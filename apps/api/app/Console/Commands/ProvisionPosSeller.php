<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Idempotently provisions the technical POS seller outlet. It has no
 * territory, no real phone (reserved placeholder), is inactive so legacy
 * "active outlet" aggregates skip it, and is registered in the restrictive
 * `pos_seller_outlets` table. Safe to re-run.
 */
class ProvisionPosSeller extends Command
{
    protected $signature = 'pos:provision-seller {--name=Kasir POS (Technical Seller) : Display name used only when the seller is first created}';

    protected $description = 'Create or verify the protected technical POS seller outlet (idempotent)';

    public function handle(): int
    {
        $outlet = DB::transaction(fn (): Outlet => $this->provision());

        $this->info("Technical POS seller outlet #{$outlet->id} is provisioned.");

        return self::SUCCESS;
    }

    private function provision(): Outlet
    {
        $registeredId = DB::table('pos_seller_outlets')->value('outlet_id');
        if ($registeredId !== null) {
            $outlet = Outlet::query()->whereKey($registeredId)->lockForUpdate()->firstOrFail();
            if (! $outlet->is_pos_seller || $outlet->territory_id !== null) {
                $outlet->forceFill(['is_pos_seller' => true, 'territory_id' => null])->save();
            }

            return $outlet;
        }

        $canonical = Outlet::canonicalizePhone(Outlet::POS_SELLER_PLACEHOLDER_PHONE);
        if (Outlet::query()->where('canonical_phone', $canonical)->exists()) {
            throw new RuntimeException('The reserved POS seller placeholder phone is already used by an unregistered outlet.');
        }

        $outlet = new Outlet([
            'name' => (string) $this->option('name'),
            'phone' => Outlet::POS_SELLER_PLACEHOLDER_PHONE,
            'address' => '-',
            'city' => '-',
            'district' => '-',
            'is_active' => false,
        ]);
        $outlet->forceFill(['is_pos_seller' => true, 'territory_id' => null])->save();

        DB::table('pos_seller_outlets')->insert([
            'outlet_id' => $outlet->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $outlet;
    }
}
