<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS delivery (POS-2). Delivery data lives beside the order, never inside its financial state:
 * - pos_delivery_details: the recipient/address and the delivery fee frozen at checkout (history never changes
 *   when the fee setting changes later).
 * - pos_delivery_returns(+items): what physically came back after a FAILED delivery, and how much of it is saleable.
 *   It records facts only; it never moves stock. Stock is restored solely by the POS refund service (no second path).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_delivery_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $table->string('recipient_name', 120);
            $table->string('phone', 40);
            $table->text('address');
            $table->text('notes')->nullable();
            $table->dateTime('scheduled_for')->nullable();
            $table->decimal('delivery_fee', 15, 2)->default(0);
            $table->string('fee_mode', 16);
            $table->timestamps();
        });

        Schema::create('pos_delivery_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_id')->unique()->constrained('deliveries')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('pos_delivery_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_delivery_return_id')->constrained('pos_delivery_returns')->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->unsignedInteger('quantity_returned');
            $table->unsignedInteger('quantity_saleable');
            $table->unique(['pos_delivery_return_id', 'order_item_id'], 'pos_return_item_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_delivery_return_items');
        Schema::dropIfExists('pos_delivery_returns');
        Schema::dropIfExists('pos_delivery_details');
    }
};
