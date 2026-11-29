<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('source', 16)->default('b2b');
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->string('source', 16)->default('b2b');
        });

        Schema::table('outlets', function (Blueprint $table): void {
            $table->boolean('is_pos_seller')->default(false);
        });
    }

    public function down(): void
    {
        // This is an additive foundation. Removing POS source/seller identity
        // after POS history exists would corrupt attribution and protection.
        // Rollback is intentionally refused; disable writes via config instead.
        throw new LogicException('The POS foundation migration is irreversible; disable POS writes instead.');
    }
};
