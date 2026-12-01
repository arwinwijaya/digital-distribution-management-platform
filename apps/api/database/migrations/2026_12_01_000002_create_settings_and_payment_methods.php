<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: key/value application settings and a payment-method master.
 * The five payment codes the payments API already accepts are seeded active,
 * so existing behaviour is unchanged until an admin deactivates one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $table): void {
            $table->string('key', 64)->primary();
            $table->text('value')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('payment_methods', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 80);
            $table->string('type', 16); // cash | transfer | other
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        DB::table('payment_methods')->insert([
            ['code' => 'cash', 'name' => 'Tunai', 'type' => 'cash', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'bank_transfer', 'name' => 'Transfer Bank', 'type' => 'transfer', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'bank', 'name' => 'Bank', 'type' => 'transfer', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'transfer', 'name' => 'Transfer', 'type' => 'transfer', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'other', 'name' => 'Lainnya', 'type' => 'other', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');
        Schema::dropIfExists('app_settings');
    }
};
