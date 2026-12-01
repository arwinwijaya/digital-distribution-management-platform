<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS full refund (D7/D8), additive and append-only.
 *
 * The original order, invoice and payment are never touched: a refund is its own immutable record, one per
 * POS order (database-unique), linked to the original payment. Returned stock is recorded per item and only
 * restocked through the stock ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
            // Always the original payment amount (full refund only), copied for immutability.
            $table->decimal('amount', 14, 2);
            $table->string('payment_method', 32);
            $table->string('reason', 255);
            // Free text supplied by the actor describing how the money was returned (also required for cash).
            // The system does not move money and never invents a provider reference.
            $table->string('reference', 64);
            $table->foreignId('refunded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 64)->unique();
            $table->string('payload_hash', 64);
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('pos_refund_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pos_refund_id')->constrained('pos_refunds')->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->unsignedInteger('quantity_sold');
            // 0..quantity_sold: only goods physically returned AND saleable go back to stock.
            $table->unsignedInteger('quantity_restocked')->default(0);
            $table->unique(['pos_refund_id', 'order_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_refund_items');
        Schema::dropIfExists('pos_refunds');
    }
};
