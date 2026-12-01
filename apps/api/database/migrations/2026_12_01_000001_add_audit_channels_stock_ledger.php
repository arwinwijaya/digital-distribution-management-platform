<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: central audit log, sales channels, stock ledger, and optional
 * channel / POS-buyer / fulfillment attribution on orders. No existing column
 * or row is altered, so rollback only drops what this migration created.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 64);
            $table->string('entity_type', 64);
            $table->string('entity_id', 64)->nullable();
            $table->string('result', 16)->default('success');
            $table->json('summary')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['entity_type', 'entity_id']);
            $table->index(['action', 'created_at']);
            $table->index('created_at');
        });

        Schema::create('sales_channels', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->string('type', 32);
            $table->text('description')->nullable();
            $table->string('address', 255)->nullable();
            $table->string('contact', 120)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            // stock_in | stock_out | adjustment | order_deduction | pos_sale
            $table->string('type', 24);
            $table->integer('quantity_change');
            $table->integer('balance_after');
            $table->string('reference_type', 32)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reason', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['product_id', 'id']);
            $table->index(['reference_type', 'reference_id']);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->foreignId('sales_channel_id')->nullable()->constrained('sales_channels')->nullOnDelete();
            $table->foreignId('pos_buyer_outlet_id')->nullable()->constrained('outlets')->nullOnDelete();
            $table->string('fulfillment_method', 16)->nullable();
        });

        DB::table('sales_channels')->insert([
            'code' => 'POS-PUSAT',
            'name' => 'POS Pusat',
            'type' => 'pos_pusat',
            'description' => 'Kasir pusat (default untuk transaksi POS).',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('sales_channel_id');
            $table->dropConstrainedForeignId('pos_buyer_outlet_id');
            $table->dropColumn('fulfillment_method');
        });
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('sales_channels');
        Schema::dropIfExists('audit_logs');
    }
};
