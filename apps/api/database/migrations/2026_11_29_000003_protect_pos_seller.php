<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registers the single technical POS seller outlet with a restrictive foreign
 * key. Ordinary B2B outlet cascades are untouched: only an outlet that has a
 * row in this registry cannot be deleted (Eloquent, query builder or raw SQL),
 * on both SQLite and PostgreSQL, without triggers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_seller_outlets', function (Blueprint $table): void {
            $table->id();
            // Constant, unique marker: at most one technical seller is registered.
            $table->string('singleton', 1)->default('x')->unique();
            $table->foreignId('outlet_id')->unique()->constrained()->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Dropping the registry would silently lift deletion protection from a
        // seller that owns POS ledger history. Refuse rather than discard it.
        $registered = DB::table('pos_seller_outlets')->exists();
        $flagged = DB::table('outlets')->where('is_pos_seller', true)->exists();
        if ($registered || $flagged) {
            throw new LogicException('The technical POS seller is registered and owns POS history; rollback is refused. Disable POS writes instead.');
        }

        Schema::dropIfExists('pos_seller_outlets');
    }
};
