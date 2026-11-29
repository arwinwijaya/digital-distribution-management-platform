<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Opaque, nullable string (never numeric: leading zeros are significant).
        // The unique index is case-sensitive on both supported engines because
        // both SQLite (BINARY default) and PostgreSQL (deterministic
        // collation) compare strings case-sensitively; NULLs may repeat.
        Schema::table('products', function (Blueprint $table): void {
            $table->string('barcode', 64)->nullable()->unique('products_barcode_unique');
        });
    }

    public function down(): void
    {
        // Barcodes are operator-entered master data used by POS scanning.
        // Never discard them silently: refuse rollback while any exist.
        if (DB::table('products')->whereNotNull('barcode')->exists()) {
            throw new LogicException('Cannot drop products.barcode while barcodes exist; clear them explicitly first.');
        }

        Schema::table('products', function (Blueprint $table): void {
            $table->dropUnique('products_barcode_unique');
            $table->dropColumn('barcode');
        });
    }
};
