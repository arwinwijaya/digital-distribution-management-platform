<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BD-08: a compensating stock movement (`order_cancellation`) points at the exact ledger row it reverses.
 *
 * Additive and reversible: one nullable column, existing rows are untouched (NULL = not a compensation). The unique
 * index makes a second compensation of the same original movement impossible at the database level, so stock can never
 * be over-restored even if two requests race past the application checks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->foreignId('reverses_movement_id')->nullable()->after('reference_id')
                ->constrained('stock_movements')->restrictOnDelete();
            $table->unique('reverses_movement_id', 'stock_movements_reverses_movement_unique');
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropUnique('stock_movements_reverses_movement_unique');
            $table->dropConstrainedForeignId('reverses_movement_id');
        });
    }
};
