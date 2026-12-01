<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Server-assigned B2B sales channel (additive).
 *
 * - `outlets.default_sales_channel_id`: an optional per-outlet default, set by an administrator.
 * - Two source-based fallback channels the server uses when an outlet has no usable default:
 *   `B2B-OUTLET` (outlet places its own order) and `B2B-SALES` (a sales rep orders for the outlet).
 *
 * Existing orders keep `sales_channel_id = NULL`: history is never re-attributed or fabricated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outlets', function (Blueprint $table): void {
            $table->foreignId('default_sales_channel_id')->nullable()->constrained('sales_channels')->nullOnDelete();
        });

        $now = now();
        DB::table('sales_channels')->insertOrIgnore([
            ['code' => 'B2B-OUTLET', 'name' => 'Pesanan Outlet (B2B)', 'type' => 'direct_sales', 'description' => 'Default untuk pesanan yang dibuat outlet sendiri.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'B2B-SALES', 'name' => 'Pesanan via Sales (B2B)', 'type' => 'direct_sales', 'description' => 'Default untuk pesanan yang dibuat sales atas nama outlet.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::table('outlets', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('default_sales_channel_id');
        });
        // The two seeded channels are left in place: orders may already reference them.
    }
};
