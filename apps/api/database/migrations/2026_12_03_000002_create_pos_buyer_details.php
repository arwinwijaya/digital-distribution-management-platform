<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D3 / G-POS-02: optional walk-in buyer name and phone captured at POS checkout.
 *
 * This is order metadata, not a customer entity: one optional row per POS order, only written when the cashier
 * supplied at least one field, and kept off `orders` so generic order serializers/exports never carry the personal
 * data. Additive and backward compatible: existing orders simply have no row (they render as "Walk-in").
 * restrictOnDelete keeps the financial record and its metadata together.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_buyer_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $table->string('walk_in_name', 120)->nullable();
            $table->string('walk_in_phone', 40)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_buyer_details');
    }
};
