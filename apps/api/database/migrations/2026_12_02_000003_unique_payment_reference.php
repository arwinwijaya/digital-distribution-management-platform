<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A verification reference (bank/QRIS transaction id) may back only one payment per method.
 * NULLs are distinct in both PostgreSQL and SQLite, so cash, legacy and reference-less rows are
 * unaffected; the application checks first and this index is the race-proof backstop.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->unique(['payment_method', 'verification_reference'], 'payments_method_reference_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropUnique('payments_method_reference_unique');
        });
    }
};
